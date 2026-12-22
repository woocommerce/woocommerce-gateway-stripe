<?php

use Automattic\WooCommerce\Enums\OrderStatus;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handles and process orders from asyncronous flows.
 *
 * @since 4.0.0
 */
class WC_Stripe_Order_Handler extends WC_Stripe_Payment_Gateway {
	/**
	 * Singleton instance of the class.
	 *
	 * @var WC_Stripe_Order_Handler|null
	 */
	private static $_this;

	/**
	 * Stripe error types that clear up on their own, so a later check can still get an answer.
	 *
	 * @since 11.3.0
	 *
	 * @var string[]
	 */
	private const TEMPORARY_STRIPE_ERROR_TYPES = [ 'api_error' ];

	/**
	 * Stripe error codes that clear up on their own. Stripe sends rate limits and lock timeouts as a 429
	 * with type invalid_request_error, the same type as permanent errors, so only the code tells them apart.
	 *
	 * @since 11.3.0
	 *
	 * @var string[]
	 */
	private const TEMPORARY_STRIPE_ERROR_CODES = [ 'rate_limit', 'lock_timeout' ];

	private const UPDATE_ORDER_FRAUD_AND_RISK_FLAGS_JOB_DELAY = 2 * MINUTE_IN_SECONDS;
	/**
	 * Open Checkout Sessions of orders the hold-stock cron is about to cancel, keyed by order ID.
	 *
	 * @since 11.3.0
	 *
	 * @var array<int, string>
	 */
	private $open_checkout_sessions_to_expire = [];

	/**
	 * Constructor.
	 *
	 * @since 4.0.0
	 * @version 4.0.0
	 */
	public function __construct() {
		self::$_this = $this;
	}

	/**
	 * Registers the handler's hooks. Kept out of the constructor so
	 * instantiating the class never stacks duplicate callbacks; the bootstrap
	 * calls this exactly once.
	 *
	 * @since 11.0.0
	 * @return void
	 */
	public function register_hooks(): void {
		add_action( 'wp', [ $this, 'maybe_process_redirect_order' ] );
		add_action( 'woocommerce_order_status_processing', [ $this, 'capture_payment' ] );
		add_action( 'woocommerce_order_status_completed', [ $this, 'capture_payment' ] );
		add_action( 'woocommerce_order_status_cancelled', [ $this, 'cancel_payment' ] );
		add_action( 'woocommerce_order_status_refunded', [ $this, 'cancel_payment' ] );
		add_filter( 'woocommerce_tracks_event_properties', [ $this, 'woocommerce_tracks_event_properties' ], 10, 2 );

		add_action( 'woocommerce_cancel_unpaid_order', [ $this, 'prevent_cancelling_orders_awaiting_action' ], 10, 2 );
		add_filter( 'woocommerce_cancel_unpaid_order', [ $this, 'expire_open_checkout_session_before_cancelling' ], PHP_INT_MAX, 2 );

		add_action( 'add_meta_boxes', [ $this, 'add_fraud_and_risk_meta_box' ], 10, 2 );
		add_filter( 'is_protected_meta', [ $this, 'hide_fraud_and_risk_meta_field' ], 10, 3 );

		add_action( 'woocommerce_admin_order_totals_after_total', [ $this, 'show_warning_for_uncaptured_orders' ] );
		add_action( 'wc_stripe_update_order_fraud_and_risk_flags', [ self::class, 'update_order_fraud_and_risk_flags' ] );
	}

	/**
	 * Public access to instance object.
	 *
	 * @since 4.0.0
	 * @version 4.0.0
	 * @return WC_Stripe_Order_Handler
	 */
	public static function get_instance() {
		if ( null === self::$_this ) {
			self::$_this = new self();
		}
		return self::$_this;
	}

	/**
	 * Shows a warning message about editing uncaptured orders.
	 *
	 * @param int $order_id The order ID to show the warning for (if warranted).
	 * @return void
	 */
	public function show_warning_for_uncaptured_orders( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order ) {
			return;
		}

		// Bail if payment method is not manual capture supporting stripe method.
		if ( ! WC_Stripe_Helper::payment_method_allows_manual_capture( $order->get_payment_method() ) ) {
			return;
		}

		$gateway = WC_Stripe::get_instance()->get_main_stripe_gateway();

		// Bail if the order is already captured or if manual capture is disabled.
		if ( WC_Stripe_Order_Helper::get_instance()->is_stripe_charge_captured( $order ) || $gateway->is_automatic_capture_enabled() ) {
			return;
		}

		try {
			$intent = $this->get_intent_from_order( $order );
			if ( $intent && WC_Stripe_Intent_Status::REQUIRES_CAPTURE === $intent->status ) {
				$capture_notice  = __( 'Attempting to capture more than the authorized amount will fail with an error.', 'woocommerce-gateway-stripe' );
				$capture_tooltip = __( 'You may edit the order to have a total less than or equal to the original authorized amount.', 'woocommerce-gateway-stripe' );
				echo esc_html( $capture_notice ) . wp_kses_post( wc_help_tip( $capture_tooltip ) );
			}
		} catch ( Exception $e ) {
			WC_Stripe_Logger::error( 'Error getting intent from order: ' . $order_id, [ 'error_message' => $e->getMessage() ] );
		}
	}

	/**
	 * Processes payments.
	 *
	 * Note at this time the original source has already been
	 * saved to a customer card (if applicable) from process_payment.
	 *
	 * @since 4.0.0
	 * @since 4.1.8 Add $previous_error parameter.
	 * @param int   $order_id       The order ID to process the payment for.
	 * @param bool  $retry          Whether to retry the payment.
	 * @param mixed $previous_error Any error message from previous request. Defaults to false.
	 * @return void
	 */
	public function process_redirect_payment( $order_id, $retry = true, $previous_error = false ) {
		$order = null;
		try {
			$source = isset( $_GET['source'] ) ? wc_clean( wp_unslash( $_GET['source'] ) ) : '';

			if ( empty( $source ) ) {
				return;
			}

			if ( empty( $order_id ) ) {
				return;
			}

			$order = wc_get_order( $order_id );

			if ( ! $order instanceof WC_Order ) {
				return;
			}

			if ( $order->has_status( [ OrderStatus::PROCESSING, OrderStatus::COMPLETED, OrderStatus::ON_HOLD ] ) ) {
				return;
			}

			// Result from Stripe API request.
			$response = null;

			$order_helper = WC_Stripe_Order_Helper::get_instance();

			// This will throw exception if not valid.
			$order_helper->validate_minimum_order_amount( $order );

			WC_Stripe_Logger::info( "Info: (Redirect) Begin processing payment for order $order_id for the amount of {$order->get_total()}" );

			// Lock the order or return if the order is already locked.
			if ( $order_helper->lock_order_payment( $order ) ) {
				return;
			}

			/**
			 * First check if the source is chargeable at this time. If not,
			 * webhook will take care of it later.
			 */
			$source_info = WC_Stripe_API::get_payment_method( $source );

			if ( ! empty( $source_info->error ) ) {
				throw new WC_Stripe_Exception( print_r( $source_info, true ), $source_info->error->message );
			}

			if ( 'failed' === $source_info->status || 'canceled' === $source_info->status ) {
				throw new WC_Stripe_Exception( print_r( $source_info, true ), __( 'Unable to process this payment, please try again or use alternative method.', 'woocommerce-gateway-stripe' ) );
			}

			// If already consumed, then ignore request.
			if ( 'consumed' === $source_info->status ) {
				return;
			}

			// If not chargeable, then ignore request.
			if ( 'chargeable' !== $source_info->status ) {
				return;
			}

			// Prep source object.
			$prepared_source         = $this->prepare_order_source( $order );
			$prepared_source->status = 'chargeable';

			/*
			 * If we're doing a retry and source is chargeable, we need to pass
			 * a different idempotency key and retry for success.
			 */
			if ( $this->need_update_idempotency_key( $prepared_source, $previous_error ) ) {
				add_filter( 'wc_stripe_idempotency_key', [ $this, 'change_idempotency_key' ], 10, 2 );
			}

			// Make the request.
			$response = WC_Stripe_API::request( $this->generate_payment_request( $order, $prepared_source ), 'charges', 'POST', true );
			$headers  = $response['headers'];
			$response = $response['body'];

			if ( ! empty( $response->error ) ) {
				// Customer param wrong? The user may have been deleted on stripe's end. Remove customer_id. Can be retried without.
				if ( $this->is_no_such_customer_error( $response->error ) ) {
					delete_user_option( $order->get_customer_id(), '_stripe_customer_id' );
					$order_helper->delete_stripe_customer_id( $order );
					$order->save();
				}

				if ( $this->is_no_such_token_error( $response->error ) && $prepared_source->token_id ) {
					// Source param wrong? The CARD may have been deleted on stripe's end. Remove token and show message.
					$wc_token = WC_Payment_Tokens::get( $prepared_source->token_id );
					$wc_token->delete();
					$localized_message = __( 'This card is no longer available and has been removed.', 'woocommerce-gateway-stripe' );
					$order->add_order_note( $localized_message );
					throw new WC_Stripe_Exception( print_r( $response, true ), $localized_message );
				}

				// We want to retry.
				if ( $this->is_retryable_error( $response->error ) ) {
					// Unlock the order before retrying.
					$order_helper->unlock_order_payment( $order );

					if ( $retry ) {
						// Don't do anymore retries after this.
						if ( 5 <= $this->retry_interval ) {
							$this->process_redirect_payment( $order_id, false, $response->error );
							return;
						}

						sleep( $this->retry_interval );

						++$this->retry_interval;
						$this->process_redirect_payment( $order_id, true, $response->error );
						return;
					} else {
						$localized_message = __( 'Sorry, we are unable to process your payment at this time. Please retry later.', 'woocommerce-gateway-stripe' );
						$order->add_order_note( $localized_message );
						throw new WC_Stripe_Exception( print_r( $response, true ), $localized_message );
					}
				}

				$message = WC_Stripe_Helper::get_localized_error_message_from_response( $response );

				throw new WC_Stripe_Exception( print_r( $response, true ), $message );
			}

			// To prevent double processing the order on WC side.
			if ( ! $this->is_original_request( $headers ) ) {
				return;
			}

			/**
			 * Fires after a redirect payment is processed.
			 * Deprecated in favor of wc_gateway_stripe_process_payment_charge.
			 *
			 * @deprecated 9.7.0
			 * @param object   $response The response object.
			 * @param WC_Order $order    The order object.
			*/
			do_action_deprecated(
				'wc_gateway_stripe_process_redirect_payment',
				[ $response, $order ],
				'9.7.0',
				'wc_gateway_stripe_process_payment_charge',
				'The wc_gateway_stripe_process_redirect_payment action is deprecated. Use wc_gateway_stripe_process_payment_charge instead.'
			);

			$this->process_response( $response, $order );

		} catch ( WC_Stripe_Exception $e ) {
			WC_Stripe_Logger::error( 'Error processing redirect payment for order: ' . $order_id, [ 'error_message' => $e->getMessage() ] );

			/**
			 * Fires after redirect payment processing fails.
			 *
			 * @param WC_Stripe_Exception $exception The exception raised during redirect payment processing.
			 * @param WC_Order            $order     The order that failed payment processing.
			 */
			do_action( 'wc_gateway_stripe_process_redirect_payment_error', $e, $order );

			/* translators: error message */
			$order->update_status( OrderStatus::FAILED, sprintf( __( 'Stripe payment failed: %s', 'woocommerce-gateway-stripe' ), $e->getLocalizedMessage() ) );

			// Unlock the order.
			$order_helper->unlock_order_payment( $order );

			wc_add_notice( $e->getLocalizedMessage(), 'error' );
			wp_safe_redirect( wc_get_checkout_url() );
			exit;
		}

		// Unlock the order.
		$order_helper->unlock_order_payment( $order );
	}

	/**
	 * Processes the orders that are redirected.
	 *
	 * @since 4.0.0
	 * @version 4.0.0
	 * @return void
	 */
	public function maybe_process_redirect_order() {
		$gateway = WC_Stripe::get_instance()->get_main_stripe_gateway();

		if ( is_a( $gateway, 'WC_Stripe_UPE_Payment_Gateway' ) ) {
			// The Checkout Sessions (Adaptive Pricing) return URL uses its own
			// nonce action and validation lifecycle, so it has its own dispatcher.
			// Short-circuits internally when the request isn't a CS return.
			$gateway->maybe_process_checkout_session_redirect();
			$gateway->maybe_process_upe_redirect();
		} else {
			$this->maybe_process_legacy_redirect();
		}
	}

	/**
	 * Processes redirect payment for stores with legacy checkout experience enabled.
	 *
	 * @since 8.3.0
	 * @return void
	 */
	private function maybe_process_legacy_redirect() {
		if ( ! is_order_received_page() || empty( $_GET['client_secret'] ) || empty( $_GET['source'] ) ) {
			return;
		}

		$order_id = isset( $_GET['order_id'] ) ? wc_clean( wp_unslash( $_GET['order_id'] ) ) : '';

		$this->process_redirect_payment( $order_id );
	}

	/**
	 * Capture payment when the order is changed from on-hold to complete or processing.
	 *
	 * @since 3.1.0
	 * @version 4.0.0
	 * @param  int|WC_Order $order_id The order ID or WC_Order object to capture the payment for.
	 * @return stdClass|void Result of payment capture.
	 */
	public function capture_payment( $order_id ) {
		$result       = new stdClass();
		$order        = wc_get_order( $order_id );
		$order_helper = WC_Stripe_Order_Helper::get_instance();

		if ( ! $order instanceof WC_Order ) {
			return;
		}

		if ( WC_Stripe_Helper::payment_method_allows_manual_capture( $order->get_payment_method() ) ) {
			$charge             = $order->get_transaction_id();
			$is_stripe_captured = false;

			if ( $charge && $order_helper->is_stripe_charge_authorized_only( $order ) ) {
				$order_total = $order->get_total();

				if ( 0 < $order->get_total_refunded() ) {
					$order_total = $order_total - $order->get_total_refunded();
				}

				$intent = $this->get_intent_from_order( $order );
				if ( $intent ) {
					// If the order has a Payment Intent, then the Intent itself must be captured, not the Charge
					if ( ! empty( $intent->error ) ) {
						/* translators: error message */
						$order->add_order_note( sprintf( __( 'Unable to capture charge! %s', 'woocommerce-gateway-stripe' ), $intent->error->message ) );
					} elseif ( WC_Stripe_Intent_Status::REQUIRES_CAPTURE === $intent->status ) {
						$level3_data = $this->get_level3_data_from_order( $order );
						$result      = WC_Stripe_API::request_with_level3_data(
							[
								'amount'   => WC_Stripe_Helper::get_stripe_amount( $order_total ),
								'expand[]' => 'charges.data.balance_transaction',
							],
							'payment_intents/' . $intent->id . '/capture',
							$level3_data,
							$order
						);

						if ( ! empty( $result->error ) ) {
							/* translators: error message */
							$order->update_status( OrderStatus::FAILED, sprintf( __( 'Unable to capture charge! %s', 'woocommerce-gateway-stripe' ), $result->error->message ) );
						} else {
							$is_stripe_captured = true;
							$result             = $this->get_latest_charge_from_intent( $result );
						}
					} elseif ( WC_Stripe_Intent_Status::SUCCEEDED === $intent->status ) {
						$is_stripe_captured = true;
					}
				} else {
					// The order doesn't have a Payment Intent, fall back to capturing the Charge directly

					// First retrieve charge to see if it has been captured.
					$result = WC_Stripe_API::retrieve( 'charges/' . $charge );

					if ( ! empty( $result->error ) ) {
						/* translators: error message */
						$order->add_order_note( sprintf( __( 'Unable to capture charge! %s', 'woocommerce-gateway-stripe' ), $result->error->message ) );
					} elseif ( false === $result->captured ) {
						$level3_data = $this->get_level3_data_from_order( $order );
						$result      = WC_Stripe_API::request_with_level3_data(
							[
								'amount'   => WC_Stripe_Helper::get_stripe_amount( $order_total ),
								'expand[]' => 'balance_transaction',
							],
							'charges/' . $charge . '/capture',
							$level3_data,
							$order
						);

						if ( ! empty( $result->error ) ) {
							/* translators: error message */
							$order->update_status( OrderStatus::FAILED, sprintf( __( 'Unable to capture charge! %s', 'woocommerce-gateway-stripe' ), $result->error->message ) );
						} else {
							$is_stripe_captured = true;
						}
					} elseif ( true === $result->captured ) {
						$is_stripe_captured = true;
					}
				}

				if ( $is_stripe_captured ) {
					/* translators: transaction id */
					$order->add_order_note( sprintf( __( 'Stripe charge complete (Charge ID: %s)', 'woocommerce-gateway-stripe' ), $result->id ) );
					$order_helper->set_stripe_charge_captured( $order, true );

					// Store other data such as fees
					$order->set_transaction_id( $result->id );

					$order->save();

					$balance_transaction_id = $this->get_balance_transaction_id_from_charge( $result );

					if ( ! empty( $balance_transaction_id ) ) {
						$this->update_fees( $order, $balance_transaction_id, true );
					}
				}

				// This hook fires when admin manually changes order status to processing or completed.
				/**
				 * Fires after a manually captured Stripe charge is processed.
				 *
				 * @param WC_Order $order  Order associated with the manual capture.
				 * @param object   $result Stripe capture response.
				 */
				do_action( 'woocommerce_stripe_process_manual_capture', $order, $result );
				return $result;
			}
		}
	}

	/**
	 * Cancel pre-auth on refund/cancellation.
	 *
	 * @since 3.1.0
	 * @version 4.2.2
	 * @param  int $order_id The order ID to cancel the payment for.
	 * @return void
	 */
	public function cancel_payment( $order_id ) {
		$order = wc_get_order( $order_id );

		if ( ! $order instanceof WC_Order ) {
			return;
		}

		if ( WC_Stripe_Helper::payment_method_allows_manual_capture( $order->get_payment_method() ) ) {
			// Only a known authorize-only charge is voided: this hook also fires on transitions
			// made without wanting a gateway refund (e.g. "Refund manually"). With the flag merely
			// missing, process_refund() would resolve it from Stripe and, if the charge turns out
			// to be captured, issue a full refund nobody asked for.
			if ( WC_Stripe_Order_Helper::get_instance()->is_stripe_charge_authorized_only( $order ) ) {
				// To cancel a pre-auth, we need to refund the charge.
				$this->process_refund( $order_id );
			}

			// This hook fires when admin manually changes order status to cancel.
			/**
			 * Fires after a manually canceled Stripe pre-authorization is processed.
			 *
			 * @param WC_Order $order Order associated with the manual cancellation.
			 */
			do_action( 'woocommerce_stripe_process_manual_cancel', $order );
		}
	}

	/**
	 * Filter. Adds additional meta data to Tracks events.
	 * Note that this filter is only called if WC_Site_Tracking::is_tracking_enabled.
	 *
	 * @since 4.5.1
	 * @param mixed  $properties          Properties to be appended to.
	 * @param string $prefixed_event_name Event name, e.g. orders_edit_status_change.
	 * @return mixed
	 */
	public function woocommerce_tracks_event_properties( $properties, $prefixed_event_name ) {
		// Not the desired event? Bail.
		if ( 'wcadmin_orders_edit_status_change' != $prefixed_event_name ) {
			return $properties;
		}

		// Properties not an array? Bail.
		if ( ! is_array( $properties ) ) {
			return $properties;
		}

		// No payment_method in properties? Bail.
		if ( ! array_key_exists( 'payment_method', $properties ) ) {
			return $properties;
		}

		// Not stripe? Bail.
		if ( 'stripe' != $properties['payment_method'] ) {
			return $properties;
		}

		$properties['admin_email']                        = get_option( 'admin_email' );
		$properties['is_live']                            = WC_Stripe_Mode::is_live();
		$properties['woocommerce_gateway_stripe_version'] = WC_STRIPE_VERSION;
		$properties['woocommerce_default_country']        = get_option( 'woocommerce_default_country' );

		return $properties;
	}

	/**
	 * Prevents WooCommerce's hold stock feature from cancelling Stripe orders that are awaiting action from the customer,
	 * whether it's waiting for the customer to complete 3DS or waiting for the redirect/webhook
	 * to be processed to complete the payment.
	 *
	 * This function uses the _stripe_payment_awaiting_action meta to determine if the order is waiting for customer action, however if the order has
	 * been pending for more than a day and still has this meta, we assume it's been abandoned and should be cancelled. That one-day cutoff is for
	 * abandoned card authentication. A US bank PaymentIntent still in requires_action or requires_confirmation is waiting on verification, which
	 * can take days, so it is kept until Stripe settles it or the verification itself ends.
	 *
	 * @since 6.9.0
	 *
	 * @param bool     $cancel_order Whether to cancel the order.
	 * @param WC_Order $order        The order object.
	 *
	 * @return bool
	 */
	public function prevent_cancelling_orders_awaiting_action( $cancel_order, $order ) {
		if ( ! $cancel_order || ! $order instanceof WC_Order ) {
			return $cancel_order;
		}

		$order_helper = WC_Stripe_Order_Helper::get_instance();

		// Bail if the payment method is not stripe or `stripe_{apm_method}`.
		if ( ! $order_helper->is_stripe_gateway_order( $order ) ) {
			return $cancel_order;
		}

		// Never cancel an order that has already been paid. A race between the Store API checkout
		// and the Stripe webhook can leave a paid order stuck at `pending` (payment meta written,
		// status transition lost), which wc_cancel_unpaid_orders() would otherwise cancel.
		if ( $order->get_date_paid( 'edit' ) ) {
			$this->surface_prevented_paid_order_cancellation( $order );
			return false;
		}

		try {
			$intent = $this->get_stored_intent( $order );
		} catch ( Exception $e ) {
			// Stripe may hold a payment the webhook never delivered, so keep the order for the next run.
			if ( WC_Stripe_API_Outage_Status::is_in_outage() ) {
				WC_Stripe_Logger::info( "Order {$order->get_id()} was not cancelled as unpaid: Stripe is in a recorded outage, so its intent was not checked.", [ 'order_id' => $order->get_id() ] );
				return false;
			}

			WC_Stripe_Logger::error(
				"Could not check the intent of order {$order->get_id()}; it was not cancelled as unpaid.",
				[
					'order_id'      => $order->get_id(),
					'error_message' => $e->getMessage(),
				]
			);
			return false;
		}

		// Bail if the order doesn't have an intent yet.
		if ( null === $intent ) {
			return $this->is_checkout_session_order_cancellable( $order ) ? $cancel_order : false;
		}

		if ( ! empty( $intent->error ) ) {
			return $this->is_order_with_unfetchable_intent_cancellable( $order, $intent->error ) ? $cancel_order : false;
		}

		// Before cancelling, check with Stripe if the payment intent has already been paid or
		// is still being processed (which is common for async methods like ACH and Cash App Pay).
		// Capture state doesn't matter here: an authorized-but-uncaptured payment
		// (requires_capture) must also settle the order rather than be cancelled.
		// For those cases, we want to mimic the processing from webhooks.
		if ( 'payment_intent' === ( $intent->object ?? '' )
			&& in_array( $intent->status ?? '', WC_Stripe_Intent_Status::SUCCESSFUL_STATUSES, true )
		) {
			$this->maybe_process_paid_order_instead_of_cancelling( $order, $intent );
			return false;
		}

		// A SetupIntent still awaiting verification outlives the one-day window below: bank
		// microdeposits take days to confirm. Cancelling here would strand the shopper with a
		// verified payment method at Stripe and a cancelled order, because the later
		// setup_intent.succeeded webhook skips orders that are no longer payable.
		if ( self::is_setup_intent_awaiting_verification( $intent ) ) {
			return false;
		}

		// ACH is a slow PaymentIntent, so the one-day cutoff could cancel an order Stripe
		// can still debit; and Adaptive Pricing never sets _stripe_payment_awaiting_action,
		// so it misses that cutoff anyway. Settled states are handled above.
		if ( self::is_payment_intent_awaiting_bank_verification( $intent, $order ) ) {
			return false;
		}

		// If the order is awaiting action and was modified within the last day, don't cancel it.
		if ( $order_helper->is_payment_awaiting_action( $order ) && $order->get_date_modified( 'edit' )->getTimestamp() > strtotime( '-1 day' ) ) {
			$cancel_order = false;
		}

		return $cancel_order;
	}

	/**
	 * Processes a pending order whose PaymentIntent Stripe reports as paid (or as an async
	 * payment still processing), via process_response()
	 * — the same path a webhook would take. If a concurrent process holds the payment lock,
	 * nothing is processed here; blocking the cancellation is enough and the lock holder finishes.
	 *
	 * @since 11.1.0
	 *
	 * @param WC_Order $order  The pending order about to be cancelled as unpaid.
	 * @param object   $intent The PaymentIntent fetched from Stripe.
	 */
	private function maybe_process_paid_order_instead_of_cancelling( $order, $intent ): void {
		$order_helper = WC_Stripe_Order_Helper::get_instance();

		if ( $order_helper->lock_order_payment( $order ) ) {
			return;
		}

		$intent_id     = $intent->id ?? '';
		$intent_status = $intent->status ?? '';

		try {
			if ( ! $order_helper->validate_successful_intent_or_hold_order( $order, $intent ) ) {
				return;
			}

			$charge = $this->get_latest_charge_from_intent( $intent );

			if ( ! is_object( $charge ) ) {
				WC_Stripe_Logger::warning(
					"PaymentIntent {$intent_id} reports status {$intent_status} but has no charge; order cancellation blocked for order {$order->get_id()}, but order status was not updated from {$order->get_status()}.",
					[
						'order_id'      => $order->get_id(),
						'order_status'  => $order->get_status( 'edit' ),
						'intent_id'     => $intent_id,
						'intent_status' => $intent_status,
						'charge'        => $charge,
					]
				);
				return;
			}

			WC_Stripe_Logger::info(
				"Processing order {$order->get_id()} from PaymentIntent {$intent_id} ({$intent_status}) instead of cancelling it as unpaid.",
				[
					'order_id'      => $order->get_id(),
					'order_status'  => $order->get_status( 'edit' ),
					'intent_id'     => $intent_id,
					'intent_status' => $intent_status,
					'charge_id'     => $charge->id ?? '(no id)',
				]
			);

			$order->add_order_note( __( 'Stripe reports this payment as successful or still processing, but the payment confirmation never reached this site (e.g. a missed webhook). The order was updated from Stripe instead of being auto-cancelled as unpaid.', 'woocommerce-gateway-stripe' ) );

			$this->process_response( $charge, $order );
		} catch ( Exception $e ) {
			WC_Stripe_Logger::error( "Failed to update order {$order->get_id()} from its PaymentIntent before cancellation: " . $e->getMessage() );
		} finally {
			$order_helper->unlock_order_payment( $order );
		}
	}

	/**
	 * Fetches the order's stored intent from Stripe, keeping any error in the response, or null when the order has none.
	 *
	 * @since x.x.x
	 *
	 * @param WC_Order $order The pending order about to be cancelled as unpaid.
	 * @return object|null
	 * @throws WC_Stripe_Exception When Stripe can't be reached, or during a recorded outage without calling Stripe.
	 */
	protected function get_stored_intent( WC_Order $order ): ?object {
		$order_helper = WC_Stripe_Order_Helper::get_instance();
		$intent_type  = 'payment_intents';
		$intent_id    = $order_helper->get_stripe_intent_id( $order );
		if ( ! $intent_id ) {
			$intent_type = 'setup_intents';
			$intent_id   = $order_helper->get_stripe_setup_intent_id( $order );
		}

		if ( ! is_string( $intent_id ) || '' === $intent_id ) {
			return null;
		}

		// A cleanup run can reach many orders, and each lookup during an outage waits for its own timeout.
		if ( WC_Stripe_API_Outage_Status::is_in_outage() ) {
			throw new WC_Stripe_Exception( "Stripe is in a recorded outage, so {$intent_id} was not checked." ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		// Not get_intent_from_order(): it turns every Stripe error into false, which can't tell a rate limit from a missing intent.
		// The payment method is expanded because settling the order validates it.
		$intent = WC_Stripe_API::request( [], "{$intent_type}/{$intent_id}?expand[]=payment_method", 'GET' );
		if ( ! is_object( $intent ) ) {
			throw new WC_Stripe_Exception( "Unexpected response for {$intent_id}." ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		return $intent;
	}

	/**
	 * Whether an order may be cancelled when its intent lookup failed: only a permanent error, or the stock is never released.
	 *
	 * @since x.x.x
	 *
	 * @param WC_Order $order The pending order about to be cancelled as unpaid.
	 * @param mixed    $error The error Stripe returned.
	 * @return bool
	 */
	private function is_order_with_unfetchable_intent_cancellable( WC_Order $order, $error ): bool {
		$error_type   = is_string( $error->type ?? null ) ? $error->type : '';
		$error_code   = is_string( $error->code ?? null ) ? $error->code : '';
		$is_temporary = self::is_temporary_stripe_error( $error_type, $error_code );

		WC_Stripe_Logger::error(
			$is_temporary
				? "Could not check the intent of order {$order->get_id()}; it was not cancelled as unpaid."
				: "Stripe rejected the lookup of the intent of order {$order->get_id()}; it is cancelled as unpaid.",
			[
				'order_id'      => $order->get_id(),
				'error_type'    => $error_type,
				'error_code'    => $error_code,
				'error_message' => $error->message ?? '',
			]
		);

		return ! $is_temporary;
	}

	/**
	 * Whether a Stripe error may clear up on its own. An error without a type or code isn't a documented rejection.
	 *
	 * @since x.x.x
	 *
	 * @param string $error_type The error's type, or an empty string.
	 * @param string $error_code The error's code, or an empty string.
	 * @return bool
	 */
	private static function is_temporary_stripe_error( string $error_type, string $error_code ): bool {
		return in_array( $error_type, self::TEMPORARY_STRIPE_ERROR_TYPES, true )
			|| in_array( $error_code, self::TEMPORARY_STRIPE_ERROR_CODES, true )
			|| ( '' === $error_type && '' === $error_code );
	}

	/**
	 * Whether an order with no intent on record may be cancelled as unpaid, judged by its Checkout Session.
	 *
	 * A Checkout Session order only gets its intent when checkout.session.completed is processed, so a
	 * late or failed webhook would otherwise let the hold-stock cron cancel an order Stripe has already
	 * charged. Only a session that can no longer be paid is safe to cancel against: an open one is expired
	 * right before the order is cancelled, so the customer cannot pay once the order is gone.
	 *
	 * The decision rests on Stripe's state, never on the order's age: a completed session's payment can
	 * take weeks to settle (bank debits, unpaid vouchers). A temporary Stripe failure keeps the order for
	 * the next hold-stock run; a permanent one (revoked key, unknown session) never gets an answer, so the
	 * order is cancelled as before rather than holding its stock forever.
	 *
	 * Orders without a Checkout Session keep the previous behavior and stay cancellable.
	 *
	 * @since 11.3.0
	 *
	 * @param WC_Order $order The pending order about to be cancelled as unpaid.
	 * @return bool
	 */
	private function is_checkout_session_order_cancellable( WC_Order $order ): bool {
		$session_id = WC_Stripe_Order_Helper::get_instance()->get_stripe_checkout_session_id( $order );
		if ( ! is_string( $session_id ) || '' === $session_id ) {
			return true;
		}

		$log_context = [
			'order_id'            => $order->get_id(),
			'checkout_session_id' => $session_id,
		];

		// A run can reach many session orders, and each lookup during an outage waits for its own timeout.
		if ( WC_Stripe_API_Outage_Status::is_in_outage() ) {
			WC_Stripe_Logger::info( "Order {$order->get_id()} was not cancelled as unpaid: Stripe is in a recorded outage, so Checkout Session {$session_id} was not checked.", $log_context );
			return false;
		}

		try {
			// Bypass the session cache: a status that is up to an hour old can't tell a paid session from an open one.
			$session = WC_Stripe_API::request( [], 'checkout/sessions/' . $session_id . '?expand[]=payment_intent', 'GET' );
		} catch ( Exception $e ) {
			WC_Stripe_Logger::error(
				"Could not check Checkout Session {$session_id}; order {$order->get_id()} was not cancelled as unpaid.",
				array_merge( $log_context, [ 'error_message' => $e->getMessage() ] )
			);
			return false;
		}

		if ( is_object( $session ) && ! empty( $session->error ) ) {
			$error_type   = is_string( $session->error->type ?? null ) ? $session->error->type : '';
			$error_code   = is_string( $session->error->code ?? null ) ? $session->error->code : '';
			$is_temporary = self::is_temporary_stripe_error( $error_type, $error_code );

			WC_Stripe_Logger::error(
				$is_temporary
					? "Could not check Checkout Session {$session_id}; order {$order->get_id()} was not cancelled as unpaid."
					: "Stripe rejected the lookup of Checkout Session {$session_id}; order {$order->get_id()} is cancelled as unpaid.",
				array_merge(
					$log_context,
					[
						'error_type'    => $error_type,
						'error_code'    => $error_code,
						'error_message' => $session->error->message ?? '',
					]
				)
			);
			return ! $is_temporary;
		}

		if ( ! is_object( $session ) || ( $session->id ?? '' ) !== $session_id ) {
			WC_Stripe_Logger::error( "Unexpected response for Checkout Session {$session_id}; order {$order->get_id()} was not cancelled as unpaid.", $log_context );
			return false;
		}

		$session_status = is_string( $session->status ?? null ) ? $session->status : '';

		if ( 'expired' === $session_status ) {
			return true;
		}

		if ( 'open' === $session_status ) {
			// Expiring can't be undone, so it waits until every other callback has had its say on the cancellation.
			$this->open_checkout_sessions_to_expire[ $order->get_id() ] = $session_id;
			return true;
		}

		$intent_status = is_object( $session->payment_intent ?? null ) && is_string( $session->payment_intent->status ?? null )
			? $session->payment_intent->status
			: '';

		// A completed session can't be paid again, so once its intent has failed (a bounced debit, an unpaid
		// voucher) there is nothing left to wait for. Vouchers awaiting payment stay in requires_action and
		// debits in processing until Stripe settles them, however long that takes.
		if ( 'complete' === $session_status
			&& in_array( $intent_status, [ WC_Stripe_Intent_Status::CANCELED, WC_Stripe_Intent_Status::REQUIRES_PAYMENT_METHOD ], true )
		) {
			return true;
		}

		WC_Stripe_Logger::info(
			"Order {$order->get_id()} was not cancelled as unpaid: Checkout Session {$session_id} is '{$session_status}', the order is waiting for its webhook.",
			array_merge(
				$log_context,
				[
					'payment_status' => $session->payment_status ?? '',
					'intent_status'  => $intent_status,
				]
			)
		);
		return false;
	}

	/**
	 * Expires the open Checkout Session of an order the hold-stock cron is about to cancel as unpaid.
	 *
	 * Runs last on woocommerce_cancel_unpaid_order because a filter's verdict is only final once every
	 * callback has run: expiring earlier would leave a dead session on an order another callback kept,
	 * and expiring after the cancellation would let the customer pay a cancelled order in between.
	 *
	 * @since 11.3.0
	 *
	 * @param bool     $cancel_order Whether to cancel the order.
	 * @param WC_Order $order        The order object.
	 * @return bool
	 */
	public function expire_open_checkout_session_before_cancelling( $cancel_order, $order ) {
		if ( ! $order instanceof WC_Order || ! isset( $this->open_checkout_sessions_to_expire[ $order->get_id() ] ) ) {
			return $cancel_order;
		}

		$session_id = $this->open_checkout_sessions_to_expire[ $order->get_id() ];
		unset( $this->open_checkout_sessions_to_expire[ $order->get_id() ] );

		$log_context = [
			'order_id'            => $order->get_id(),
			'checkout_session_id' => $session_id,
		];

		if ( ! $cancel_order ) {
			WC_Stripe_Logger::info( "Order {$order->get_id()} was kept by another callback; its Checkout Session {$session_id} stays open.", $log_context );
			return $cancel_order;
		}

		return $this->expire_checkout_session( $order, $session_id, $log_context ) ? $cancel_order : false;
	}

	/**
	 * Expires an open Checkout Session so the customer can't pay once its order is cancelled.
	 *
	 * Stripe refuses to expire a session the customer completed in the meantime, so only a confirmed
	 * expiry lets the order go; anything else keeps it for the next hold-stock run to look at again.
	 *
	 * @since 11.3.0
	 *
	 * @param WC_Order $order       The pending order about to be cancelled as unpaid.
	 * @param string   $session_id  The order's open Checkout Session.
	 * @param array    $log_context Context for log entries.
	 * @return bool Whether the session is now expired.
	 */
	private function expire_checkout_session( WC_Order $order, string $session_id, array $log_context ): bool {
		WC_Stripe_Logger::info( "Expiring open Checkout Session {$session_id} before order {$order->get_id()} is cancelled as unpaid.", $log_context );

		try {
			$session = WC_Stripe_API::request( [], 'checkout/sessions/' . $session_id . '/expire' );
		} catch ( Exception $e ) {
			$session                      = null;
			$log_context['error_message'] = $e->getMessage();
		}

		if ( is_object( $session ) && empty( $session->error ) && ( $session->id ?? '' ) === $session_id && 'expired' === ( $session->status ?? '' ) ) {
			return true;
		}

		WC_Stripe_Logger::error(
			"Could not expire Checkout Session {$session_id}; order {$order->get_id()} was not cancelled as unpaid.",
			array_merge(
				$log_context,
				[
					'session_status' => is_object( $session ) ? ( $session->status ?? '' ) : '',
					'error_code'     => is_object( $session ) ? ( $session->error->code ?? '' ) : '',
				]
			)
		);
		return false;
	}

	/**
	 * Whether the intent is a SetupIntent that Stripe has not settled yet.
	 *
	 * Only intents that can still succeed count; a failed or cancelled one stays cancellable.
	 *
	 * @param stdClass|object $intent The intent retrieved for the order.
	 * @return bool
	 */
	private static function is_setup_intent_awaiting_verification( $intent ): bool {
		if ( 'setup_intent' !== ( $intent->object ?? '' ) ) {
			return false;
		}

		return in_array(
			$intent->status ?? '',
			[
				WC_Stripe_Intent_Status::REQUIRES_ACTION,
				WC_Stripe_Intent_Status::REQUIRES_CONFIRMATION,
				WC_Stripe_Intent_Status::PROCESSING,
			],
			true
		);
	}

	/**
	 * Whether a PaymentIntent is still waiting on the customer to verify a US bank account.
	 *
	 * Card authentication uses the same requires_action status, but only for a short challenge.
	 * Bank verification (microdeposits, or a Financial Connections redirect) can stay open for
	 * days. Do not match payment_method_types: a UPE intent can list card and us_bank_account
	 * together while the customer is completing 3DS on the card.
	 *
	 * @since 11.2.0
	 *
	 * @param object   $intent The intent retrieved for the order.
	 * @param WC_Order $order  The order about to be cancelled.
	 * @return bool
	 */
	private static function is_payment_intent_awaiting_bank_verification( object $intent, WC_Order $order ): bool {
		if ( 'payment_intent' !== ( $intent->object ?? '' ) ) {
			return false;
		}

		if ( ! in_array(
			$intent->status ?? '',
			WC_Stripe_Intent_Status::REQUIRES_CONFIRMATION_OR_ACTION_STATUSES,
			true
		) ) {
			return false;
		}

		if ( 'verify_with_microdeposits' === ( $intent->next_action->type ?? '' ) ) {
			return true;
		}

		$payment_method = $intent->payment_method ?? null;
		if ( is_object( $payment_method ) ) {
			return WC_Stripe_Payment_Methods::ACH === ( $payment_method->type ?? '' );
		}

		// get_intent() expands payment_method. A bare id means that expansion is unavailable,
		// so use the method recorded on the order. An attached card must not take this path.
		if ( ! is_string( $payment_method ) || '' === $payment_method ) {
			return false;
		}

		$ach_gateway_id = WC_Stripe_UPE_Payment_Gateway::ID . '_' . WC_Stripe_Payment_Methods::ACH;
		if ( $ach_gateway_id === $order->get_payment_method() ) {
			return true;
		}

		return WC_Stripe_Payment_Methods::ACH === WC_Stripe_Order_Helper::get_instance()->get_stripe_upe_payment_type( $order );
	}

	/**
	 * Surfaces a paid-but-pending Stripe order whose auto-cancellation we just blocked via an order
	 * note and an action hook. A meta flag keeps it idempotent across wc_cancel_unpaid_orders() retries.
	 *
	 * @since 10.8.0
	 *
	 * @param WC_Order $order The paid order whose cancellation was prevented.
	 */
	private function surface_prevented_paid_order_cancellation( $order ): void {
		if ( 'yes' === $order->get_meta( '_stripe_paid_order_cancellation_prevented' ) ) {
			return;
		}

		$order->add_order_note( __( 'This order has already been paid, but its status is still pending. The Stripe gateway prevented it from being auto-cancelled as unpaid; please review and update the order status.', 'woocommerce-gateway-stripe' ) );
		$order->update_meta_data( '_stripe_paid_order_cancellation_prevented', 'yes' );
		$order->save();

		/**
		 * Fires when a paid Stripe order stuck at `pending` is prevented from being auto-cancelled as unpaid.
		 *
		 * @since 10.8.0
		 *
		 * @param WC_Order $order The paid order whose cancellation was prevented.
		 */
		do_action( 'wc_stripe_paid_order_cancellation_prevented', $order );
	}

	/**
	 * Adds a meta box for orders with flags indicating fraud or risk.
	 *
	 * @since x.x.x
	 * @param string           $post_type Post type on the classic editor or screen ID on HPOS.
	 * @param WC_Order|WP_Post $order  The order or its post on the classic editor.
	 * @return void
	 */
	public function add_fraud_and_risk_meta_box( $post_type, $order ): void {
		$screen_id = wc_get_page_screen_id( 'shop-order' );
		if ( 'shop_order' !== $post_type && ( '' === $screen_id || $screen_id !== $post_type ) ) {
			return;
		}

		$order = wc_get_order( $order );
		if ( ! ( $order instanceof WC_Order ) ) {
			return;
		}

		$fraud_flags = WC_Stripe_Order_Helper::get_instance()->get_raw_order_transaction_fraud_and_risk_flags( $order );

		if ( null === $fraud_flags ) {
			return;
		}

		if ( null === $fraud_flags->get_adverse_fraud_and_risk_flags() ) {
			return;
		}

		add_meta_box(
			'wc-stripe-fraud-and-risk',
			__( 'Stripe fraud and risk', 'woocommerce-gateway-stripe' ),
			[ $this, 'display_fraud_and_risk_meta_box' ],
			$screen_id,
			'normal',
			'high',
		);

		// Force the Stripe fraud and risk meta box to stay open.
		add_filter(
			'postbox_classes_' . $screen_id . '_wc-stripe-fraud-and-risk',
			function ( $classes ) {
				return array_diff( $classes, [ 'closed' ] );
			}
		);
	}

	/**
	 * Displays a meta box for orders with flags indicating fraud or risk.
	 *
	 * @since x.x.x
	 * @param WC_Order $order The order.
	 * @return void
	 */
	public function display_fraud_and_risk_meta_box( $order ): void {
		$order = wc_get_order( $order );

		if ( ! $order ) {
			return;
		}

		/**
		 * The order.
		 *
		 * @var WC_Order $order
		 */
		$fraud_flags = WC_Stripe_Order_Helper::get_instance()->get_raw_order_transaction_fraud_and_risk_flags( $order );

		if ( null === $fraud_flags || null === $fraud_flags->get_adverse_fraud_and_risk_flags() ) {
			return;
		}

		$check = $fraud_flags->get_risk_level();
		if ( ! is_null( $check ) ) {
			echo wp_kses_post( '<div>' . esc_html__( 'Outcome risk level:', 'woocommerce-gateway-stripe' ) . ' ' . esc_html( $check ) . '</div>' );
		}

		$check = $fraud_flags->get_stripe_risk_report();
		if ( ! is_null( $check ) ) {
			echo wp_kses_post( '<div>' . esc_html__( 'Fraud flags Stripe report:', 'woocommerce-gateway-stripe' ) . ' ' . esc_html( $check ) . '</div>' );
		}

		$check = $fraud_flags->get_user_risk_report();
		if ( ! is_null( $check ) ) {
			echo wp_kses_post( '<div>' . esc_html__( 'Fraud flags user report:', 'woocommerce-gateway-stripe' ) . ' ' . esc_html( $check ) . '</div>' );
		}

		$check = $fraud_flags->get_card_cvc_check();
		if ( ! is_null( $check ) ) {
			echo wp_kses_post( '<div>' . esc_html__( 'Payment method details card CVC check:', 'woocommerce-gateway-stripe' ) . ' ' . esc_html( $check ) . '</div>' );
		}

		$check = $fraud_flags->get_card_address_line1_check();
		if ( ! is_null( $check ) ) {
			echo wp_kses_post( '<div>' . esc_html__( 'Payment method details card address line1 check:', 'woocommerce-gateway-stripe' ) . ' ' . esc_html( $check ) . '</div>' );
		}

		$check = $fraud_flags->get_card_address_postal_code_check();
		if ( ! is_null( $check ) ) {
			echo wp_kses_post( '<div>' . esc_html__( 'Payment method details card address postal code check:', 'woocommerce-gateway-stripe' ) . ' ' . esc_html( $check ) . '</div>' );
		}

		$check = $fraud_flags->get_card_three_d_secure_result();
		if ( ! is_null( $check ) ) {
			echo wp_kses_post( '<div>' . esc_html__( 'Payment method details card 3D secure check:', 'woocommerce-gateway-stripe' ) . ' ' . esc_html( $check ) . '</div>' );
		}
	}

	/**
	 * Hides orders fraud and risk meta.
	 *
	 * @since x.x.x
	 * @param bool   $protected True if meta is protected.
	 * @param string $meta_key  Meta key name.
	 * @param string $meta_type Meta type.
	 * @return bool
	 */
	public function hide_fraud_and_risk_meta_field( $protected, $meta_key, $meta_type ) {
		if ( WC_Stripe_Order_Helper::STRIPE_CHARGE_FRAUD_FLAGS_META_NAME === $meta_key ) {
			return true;
		}

		return $protected;
	}

	/**
	 * Update an order fraud and risk flags.
	 *
	 * @since x.x.x
	 * @param int $order_id The order ID.
	 * @return void
	 */
	public static function update_order_fraud_and_risk_flags( $order_id ) {
		$order = wc_get_order( $order_id );

		if ( ! ( $order instanceof WC_Order ) ) {
			return;
		}

		$payment_intent_id = WC_Stripe_Order_Helper::get_instance()->get_stripe_intent_id( $order );

		if ( ! $payment_intent_id ) {
			return;
		}

		$payment_intent = WC_Stripe_API::retrieve( 'payment_intents/' . rawurlencode( $payment_intent_id ) . '?expand[]=latest_charge' );

		if ( ! $payment_intent ) {
			return;
		}

		$charge = $payment_intent->latest_charge ?? null;

		if ( ! is_object( $charge ) || is_wp_error( $charge ) ) {
			return;
		}

		// @phpstan-ignore argument.type (Expanded Stripe charge objects are decoded as stdClass.)
		WC_Stripe_Order_Helper::get_instance()->set_order_transaction_fraud_flags( $order, $charge );

		return;
	}

	/**
	 * Schedule an order for fraud and risk flags update.
	 *
	 * @since x.x.x
	 * @param WC_Order $order The order.
	 * @return void
	 */
	public function schedule_order_fraud_and_risk_flags_update( $order ) {
		$order_id                 = $order->get_id();
		$action_scheduler_service = new WC_Stripe_Action_Scheduler_Service();

		$action_scheduler_service->schedule_job(
			time() + self::UPDATE_ORDER_FRAUD_AND_RISK_FLAGS_JOB_DELAY,
			'wc_stripe_update_order_fraud_and_risk_flags',
			[ 'order_id' => $order_id ]
		);
	}
}
