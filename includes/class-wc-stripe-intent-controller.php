<?php

use Automattic\WooCommerce\Enums\OrderStatus;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * WC_Stripe_Intent_Controller class.
 *
 * Handles in-checkout AJAX calls, related to Payment Intents.
 */
class WC_Stripe_Intent_Controller {
	/**
	 * Session key for the payment intents this shopper's checkout created for methods without deferred intents.
	 *
	 * @since x.x.x
	 * @var string
	 */
	protected const CREATED_PAYMENT_INTENTS_SESSION_KEY = 'wc_stripe_created_payment_intent_ids';

	/**
	 * How many of the shopper's most recent intents the session remembers.
	 *
	 * @since x.x.x
	 * @var int
	 */
	protected const MAX_REMEMBERED_PAYMENT_INTENTS = 10;

	/**
	 * Holds an instance of the gateway class.
	 *
	 * @since 4.2.0
	 * @var WC_Stripe_UPE_Payment_Gateway
	 */
	protected $gateway;

	/**
	 * Adds the necessary hooks.
	 *
	 * @since 4.2.0
	 *
	 * @return void
	 */
	public function init_hooks() {
		add_action( 'wc_ajax_wc_stripe_verify_intent', [ $this, 'verify_intent' ] );
		add_action( 'wc_ajax_wc_stripe_create_setup_intent', [ $this, 'create_setup_intent' ] );

		// Use wp_ajax instead of wc_ajax to ensure only logged in users can fire this action.
		add_action( 'wp_ajax_wc_stripe_create_and_confirm_setup_intent', [ $this, 'create_and_confirm_setup_intent_ajax' ] );

		add_action( 'wc_ajax_wc_stripe_create_payment_intent', [ $this, 'create_payment_intent_ajax' ] );
		add_action( 'wc_ajax_wc_stripe_update_payment_intent', [ $this, 'update_payment_intent_ajax' ] );
		add_action( 'wc_ajax_wc_stripe_init_setup_intent', [ $this, 'init_setup_intent_ajax' ] );

		add_action( 'wc_ajax_wc_stripe_update_order_status', [ $this, 'update_order_status_ajax' ] );
		add_action( 'wc_ajax_wc_stripe_update_failed_order', [ $this, 'update_failed_order_ajax' ] );

		add_action( 'wc_ajax_wc_stripe_confirm_change_payment', [ $this, 'confirm_change_payment_from_setup_intent_ajax' ] );
	}

	/**
	 * Returns an instantiated gateway.
	 *
	 * @since 4.2.0
	 * @return WC_Stripe_Payment_Gateway
	 */
	protected function get_gateway() {
		if ( ! isset( $this->gateway ) ) {
			$gateways      = WC()->payment_gateways()->payment_gateways();
			$this->gateway = $gateways[ WC_Stripe_UPE_Payment_Gateway::ID ];
		}

		return $this->gateway;
	}

	/**
	 * Returns an instantiated UPE gateway
	 *
	 * @since 5.6.0
	 * @throws WC_Stripe_Exception if UPE is not enabled.
	 * @return WC_Stripe_UPE_Payment_Gateway
	 */
	protected function get_upe_gateway() {
		$gateway = $this->get_gateway();
		if ( ! $gateway instanceof WC_Stripe_UPE_Payment_Gateway ) {
			WC_Stripe_Logger::error( 'Error instantiating the UPE Payment Gateway, UPE is not enabled.' );
			throw new WC_Stripe_Exception( __( "We're not able to process this payment.", 'woocommerce-gateway-stripe' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}
		return $gateway;
	}

	/**
	 * Loads the order from the current request.
	 *
	 * @since 4.2.0
	 * @throws WC_Stripe_Exception An exception if there is no order ID or the order does not exist.
	 * @return WC_Order
	 */
	private function get_order_from_request() {
		if ( ! isset( $_GET['nonce'] ) || ! wp_verify_nonce( sanitize_key( $_GET['nonce'] ), 'wc_stripe_confirm_pi' ) ) {
			throw new WC_Stripe_Exception( 'missing-nonce', __( 'CSRF verification failed.', 'woocommerce-gateway-stripe' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		// Load the order ID.
		$order_id = null;
		if ( isset( $_GET['order'] ) && absint( $_GET['order'] ) ) {
			$order_id = absint( $_GET['order'] );
		}

		// Retrieve the order.
		$order = wc_get_order( $order_id );

		if ( ! $order instanceof WC_Order ) {
			throw new WC_Stripe_Exception( 'missing-order', __( 'Missing order ID for payment confirmation', 'woocommerce-gateway-stripe' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		return $order;
	}

	/**
	 * Handles successful PaymentIntent authentications.
	 *
	 * @since 4.2.0
	 *
	 * @return void
	 */
	public function verify_intent() {
		global $woocommerce;

		$order   = false;
		$gateway = $this->get_gateway();

		try {
			$order = $this->get_order_from_request();

			// Validate order status.
			if ( ! $order->has_status(
				/** This filter is documented in includes/class-wc-stripe-webhook-handler.php. */
				apply_filters(
					'wc_stripe_allowed_payment_processing_statuses',
					[ OrderStatus::PENDING, OrderStatus::FAILED ],
					$order
				)
			) ) {
				throw new WC_Stripe_Exception( 'invalid_order_status', __( "We're not able to process this payment. Please try again later.", 'woocommerce-gateway-stripe' ) );
			}

			// Validate the intent being verified.
			$order_intent_id = WC_Stripe_Order_Helper::get_instance()->get_stripe_intent_id( $order );
			if ( ! $order_intent_id || ! isset( $_GET['intent_id'] ) || $order_intent_id !== $_GET['intent_id'] ) {
				throw new WC_Stripe_Exception( 'invalid_intent', __( "We're not able to process this payment. Please try again later.", 'woocommerce-gateway-stripe' ) );
			}
		} catch ( WC_Stripe_Exception $e ) {
			// Unset the order.
			$order = null;

			/* translators: Error message text */
			$message = sprintf( __( 'Payment verification error: %s', 'woocommerce-gateway-stripe' ), $e->getLocalizedMessage() );
			wc_add_notice( esc_html( $message ), 'error' );

			$redirect_url = $woocommerce->cart->is_empty()
				? get_permalink( wc_get_page_id( 'shop' ) )
				: wc_get_checkout_url();

			$this->handle_error( $e, $redirect_url );
		}

		try {
			$gateway->verify_intent_after_checkout( $order );

			if ( isset( $_GET['save_payment_method'] ) && ! empty( $_GET['save_payment_method'] ) ) {
				$intent = $gateway->get_intent_from_order( $order );
				if ( isset( $intent->last_payment_error ) ) {
					$last_payment_error = $intent->last_payment_error;
					$source_id          = '';

					// Backwards compatibility for payment intents that use sources.
					if ( isset( $last_payment_error->payment_method->id ) ) {
						$source_id = $last_payment_error->payment_method->id;
					} elseif ( isset( $last_payment_error->source->id ) ) {
						$source_id = $last_payment_error->source->id;
					}

					// Currently, Stripe saves the payment method even if the authentication fails for 3DS cards.
					// Although, the card is not stored in DB we need to remove the source from the customer on Stripe
					// in order to keep the sources in sync with the data in DB.
					if ( ! empty( $source_id ) ) {
						$customer = new WC_Stripe_Customer( wp_get_current_user()->ID );
						$customer->delete_source( $source_id );
					}
				} else {
					$metadata = $intent->metadata;
					if ( isset( $metadata->save_payment_method ) && 'true' === $metadata->save_payment_method ) {
						$payment_method = WC_Stripe_Helper::get_payment_method_from_intent( $intent );
						$source_object  = WC_Stripe_API::get_payment_method(
							// The object on the intent may have been expanded so we need to check if it's just the ID or the full object.
							is_string( $payment_method ) ? $payment_method : $payment_method->id
						);
						$gateway->save_payment_method( $source_object );
					}
				}
			}

			if ( ! isset( $_GET['is_ajax'] ) ) {
				$redirect_url = isset( $_GET['redirect_to'] ) // wpcs: csrf ok.
					? esc_url_raw( wp_unslash( $_GET['redirect_to'] ) ) // wpcs: csrf ok.
					: $gateway->get_return_url( $order );

				wp_safe_redirect( $redirect_url );
			}

			exit;
		} catch ( WC_Stripe_Exception $e ) {
			$this->handle_error( $e, $gateway->get_return_url( $order ) );
		}
	}

	/**
	 * Handles exceptions during intent verification.
	 *
	 * @since 4.2.0
	 * @param WC_Stripe_Exception $e            The exception that was thrown.
	 * @param string              $redirect_url An URL to use if a redirect is needed.
	 *
	 * @return void
	 */
	protected function handle_error( $e, $redirect_url ) {
		// Log the exception before redirecting.
		$message = sprintf( 'PaymentIntent verification exception: %s', $e->getLocalizedMessage() );
		WC_Stripe_Logger::error( $message );

		// `is_ajax` is only used for PI error reporting, a response is not expected.
		if ( isset( $_GET['is_ajax'] ) ) {
			exit;
		}

		wp_safe_redirect( $redirect_url );
		exit;
	}

	/**
	 * Creates a Setup Intent through AJAX while adding cards.
	 *
	 * @return void
	 */
	public function create_setup_intent() {
		if (
			! is_user_logged_in()
			|| ! isset( $_POST['stripe_source_id'] )
			|| ! isset( $_POST['nonce'] )
		) {
			return;
		}

		// similar rate limiter is present in WC Core, but it's executed on page submission (and not on AJAX calls).
		$wc_add_payment_method_rate_limit_id = 'add_payment_method_' . get_current_user_id();
		if ( WC_Rate_Limiter::retried_too_soon( $wc_add_payment_method_rate_limit_id ) ) {
			echo wp_json_encode(
				[
					'status' => 'error',
					'error'  => [
						'type'    => 'setup_intent_error',
						'message' => __( 'Failed to save payment method.', 'woocommerce-gateway-stripe' ),
					],
				]
			);
			exit;
		}

		try {
			$source_id = wc_clean( wp_unslash( $_POST['stripe_source_id'] ) );

			// 1. Verify.
			if (
				! wp_verify_nonce( sanitize_key( $_POST['nonce'] ), 'wc_stripe_create_si' )
				|| ! ( 0 === strpos( $source_id, 'src_' ) || 0 === strpos( $source_id, 'pm_' ) )
			) {
				throw new Exception( __( 'Unable to verify your request. Please reload the page and try again.', 'woocommerce-gateway-stripe' ) );
			}

			// 2. Load the customer ID (and create a customer eventually).
			$customer = new WC_Stripe_Customer( wp_get_current_user()->ID );
			$customer->maybe_create_customer();

			// 3. Fetch the source object.
			$source_object = WC_Stripe_API::get_payment_method( $source_id );

			if ( ! empty( $source_object->error ) ) {
				throw new Exception( $source_object->error->message );
			}
			if ( is_wp_error( $source_object ) ) {
				throw new Exception( $source_object->get_error_message() );
			}

			// SEPA Direct Debit payments do not require any customer action after the source has been created.
			// Once the customer has provided their IBAN details and accepted the mandate, no further action is needed and the resulting source is directly chargeable.
			if ( WC_Stripe_Payment_Methods::SEPA_DEBIT === $source_object->type ) {
				$response = [
					'status' => 'success',
				];
				echo wp_json_encode( $response );
				return;
			}

			// 4. Generate the setup intent
			$setup_intent = WC_Stripe_API::request(
				[
					'customer'             => $customer->get_id(),
					'confirm'              => 'true',
					'payment_method'       => $source_id,
					'payment_method_types' => [ $source_object->type ],
				],
				'setup_intents'
			);

			if ( ! empty( $setup_intent->error ) ) {
				WC_Stripe_Logger::error( 'Failed create Setup Intent while saving a card.', [ 'response' => $setup_intent ] );
				throw new Exception( __( 'Your card could not be set up for future usage.', 'woocommerce-gateway-stripe' ) );
			}

			// 5. Respond.
			if ( WC_Stripe_Intent_Status::REQUIRES_ACTION === $setup_intent->status ) {
				$response = [
					'status'        => WC_Stripe_Intent_Status::REQUIRES_ACTION,
					'client_secret' => $setup_intent->client_secret,
				];
			} elseif ( WC_Stripe_Intent_Status::REQUIRES_PAYMENT_METHOD === $setup_intent->status
				|| WC_Stripe_Intent_Status::REQUIRES_CONFIRMATION === $setup_intent->status
				|| WC_Stripe_Intent_Status::CANCELED === $setup_intent->status ) {
				// These statuses should not be possible, as such we return an error.
				$response = [
					'status' => 'error',
					'error'  => [
						'type'    => 'setup_intent_error',
						'message' => __( 'Failed to save payment method.', 'woocommerce-gateway-stripe' ),
					],
				];
			} else {
				// This should only be reached when status is `processing` or `succeeded`, which are
				// the only statuses that we haven't explicitly handled.
				$response = [
					'status' => 'success',
				];
			}
		} catch ( Exception $e ) {
			$response = [
				'status' => 'error',
				'error'  => [
					'type'    => 'setup_intent_error',
					'message' => $e->getMessage(),
				],
			];
		}

		echo wp_json_encode( $response );
		exit;
	}

	/**
	 * Handle AJAX requests for creating a payment intent for Stripe UPE.
	 *
	 * @return void
	 */
	public function create_payment_intent_ajax() {
		try {
			$is_nonce_valid = check_ajax_referer( 'wc_stripe_create_payment_intent_nonce', false, false );
			if ( ! $is_nonce_valid ) {
				throw new Exception( __( "We're not able to process this payment. Please refresh the page and try again.", 'woocommerce-gateway-stripe' ) );
			}

			// If paying from order, we need to get the total from the order instead of the cart.
			$order_id            = isset( $_POST['stripe_order_id'] ) ? absint( $_POST['stripe_order_id'] ) : null;
			$order_key           = isset( $_POST['order_key'] ) ? wc_clean( wp_unslash( $_POST['order_key'] ) ) : null;
			$payment_method_type = isset( $_POST['payment_method_type'] ) ? wc_clean( wp_unslash( $_POST['payment_method_type'] ) ) : '';

			if ( $order_id ) {
				$order = wc_get_order( $order_id );

				$order_key = is_string( $order_key ) ? $order_key : null;

				if ( ! $this->should_allow_intent_creation( $order, $order_key ) ) {
					throw new Exception( __( 'Unable to process your request. Please reload the page and try again.', 'woocommerce-gateway-stripe' ) );
				}
			}

			$payment_intent = $this->create_payment_intent( $order_id, $payment_method_type );
			$this->remember_created_payment_intent( $payment_intent['id'] );

			wp_send_json_success( $payment_intent, 200 );
		} catch ( Exception $e ) {
			WC_Stripe_Logger::error( 'Create payment intent error.', [ 'error_message' => $e->getMessage() ] );
			// Send back error so it can be displayed to the customer.
			wp_send_json_error(
				[
					'error' => [
						'message' => $e->getMessage(),
					],
				]
			);
		}
	}

	/**
	 * Checks if the intent creation should be allowed for the given order and order key.
	 *
	 * @param WC_Order|WC_Order_Refund|bool $order     The order to check, may be an order, refund, or false.
	 * @param string|null                   $order_key The order key to check. May be null or ''.
	 * @return bool True if the intent creation should be allowed, false otherwise.
	 */
	private function should_allow_intent_creation( $order, ?string $order_key ): bool {
		if ( ! $order instanceof WC_Order || ! $order->needs_payment() ) {
			return false;
		}

		if ( ! current_user_can( 'pay_for_order', $order->get_id() ) ) {
			return false;
		}

		if ( null !== $order_key && '' !== $order_key ) {
			// An order key was provided, it must match the order key.
			return $order->key_is_valid( $order_key );
		}

		// The caller didn't provide an order key, so we only allow intent creation if the order was associated with a logged-in user.
		$order_customer_id = (int) $order->get_customer_id();
		if ( $order_customer_id <= 0 ) {
			return false;
		}

		// At this stage, the current user has permissions to pay for the order, so we allow intent creation.
		return true;
	}

	/**
	 * Creates payment intent using current cart or order and store details.
	 *
	 * @param int|null    $order_id The id of the order if intent created from Order.
	 * @param string|null $payment_method_type The type of payment method to use for the intent.
	 *
	 * @throws Exception - If the create intent call returns with an error.
	 * @return array
	 */
	public function create_payment_intent( $order_id = null, $payment_method_type = null ) {
		$amount   = WC()->cart->get_total( false );
		$currency = get_woocommerce_currency();
		$order    = wc_get_order( $order_id );
		if ( is_a( $order, 'WC_Order' ) ) {
			$amount   = $order->get_total();
			$currency = $order->get_currency();
		}

		$gateway                 = $this->get_upe_gateway();
		$enabled_payment_methods = $gateway->get_upe_enabled_at_checkout_payment_method_ids( $order_id );
		if ( $payment_method_type ) {
			$enabled_payment_methods = in_array( $payment_method_type, $enabled_payment_methods, true ) ? [ $payment_method_type ] : [];
		}
		$enabled_payment_methods = array_values(
			array_filter(
				$enabled_payment_methods,
				function ( $payment_method_id ) use ( $gateway ) {
					$payment_method = $gateway->payment_methods[ $payment_method_id ] ?? null;
					return $payment_method && ! $payment_method->supports_deferred_intent();
				}
			)
		);

		if ( empty( $enabled_payment_methods ) ) {
			throw new Exception( __( 'Unable to process your request. Please reload the page and try again.', 'woocommerce-gateway-stripe' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		$capture = $gateway->is_automatic_capture_enabled();
		$request = [
			'amount'               => WC_Stripe_Helper::get_stripe_amount( $amount, strtolower( $currency ) ),
			'currency'             => strtolower( $currency ),
			'payment_method_types' => $enabled_payment_methods,
			'capture_method'       => $capture ? 'automatic' : 'manual',
		];

		if ( ! empty( $payment_method_type ) && WC_Stripe_Payment_Methods::CARD !== $payment_method_type ) {
			$statement_descriptor = $gateway->get_full_statement_descriptor();
			if ( ! empty( $statement_descriptor ) ) {
				$request['statement_descriptor'] = $statement_descriptor;
			}
		}

		$request = $this->maybe_add_mandate_options( $request, $payment_method_type );

		$payment_intent = WC_Stripe_API::request( $request, 'payment_intents' );

		if ( ! empty( $payment_intent->error ) ) {
			throw new Exception( $payment_intent->error->message ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		return [
			'id'            => $payment_intent->id,
			'client_secret' => $payment_intent->client_secret,
		];
	}

	/**
	 * Handle AJAX request for updating a payment intent for Stripe UPE.
	 *
	 * @since 5.6.0
	 *
	 * @return void
	 */
	public function update_payment_intent_ajax() {
		try {
			$is_nonce_valid = check_ajax_referer( 'wc_stripe_update_payment_intent_nonce', false, false );
			if ( ! $is_nonce_valid ) {
				throw new Exception( __( "We're not able to process this payment. Please refresh the page and try again.", 'woocommerce-gateway-stripe' ) );
			}

			$order_id                  = isset( $_POST['stripe_order_id'] ) ? absint( $_POST['stripe_order_id'] ) : null;
			$payment_intent_id         = isset( $_POST['wc_payment_intent_id'] ) ? wc_clean( wp_unslash( $_POST['wc_payment_intent_id'] ) ) : '';
			$save_payment_method       = isset( $_POST['save_payment_method'] ) ? 'yes' === wc_clean( wp_unslash( $_POST['save_payment_method'] ) ) : false;
			$selected_upe_payment_type = ! empty( $_POST['selected_upe_payment_type'] ) ? wc_clean( wp_unslash( $_POST['selected_upe_payment_type'] ) ) : '';

			$order_from_payment = WC_Stripe_Helper::get_order_by_intent_id( $payment_intent_id );
			if ( ! $order_from_payment || $order_from_payment->get_id() !== $order_id ) {
				throw new Exception( __( 'Unable to verify your request. Please reload the page and try again.', 'woocommerce-gateway-stripe' ) );
			}

			$update_intent_result = $this->update_intent( $payment_intent_id, $order_id, $save_payment_method, $selected_upe_payment_type );

			if ( ! ( $update_intent_result['success'] ?? false ) ) {
				$error_message = $update_intent_result['error'] ?? __( "We're not able to process this request. Please try again later.", 'woocommerce-gateway-stripe' );
				wp_send_json_error(
					[
						'error' => [
							'message' => $error_message,
						],
					]
				);
			} else {
				wp_send_json_success( $update_intent_result, 200 );
			}
		} catch ( Exception $e ) {
			// Send back error so it can be displayed to the customer.
			wp_send_json_error(
				[
					'error' => [
						'message' => $e->getMessage(),
					],
				]
			);
		}
	}

	/**
	 * Updates payment intent or setup intent to be able to save payment method.
	 *
	 * @since 5.6.0
	 * @version 9.4.0
	 *
	 * @param string  $intent_id                 The id of the payment intent or setup intent to update.
	 * @param int     $order_id                  The id of the order if intent created from Order.
	 * @param boolean $save_payment_method       True if saving the payment method.
	 * @param string  $selected_upe_payment_type The name of the selected UPE payment type or empty string.
	 *
	 * @throws Exception  If the update intent call returns with an error.
	 * @return array|null An array with result of the update, or nothing
	 */
	public function update_intent( $intent_id = '', $order_id = null, $save_payment_method = false, $selected_upe_payment_type = '' ) {
		$order = wc_get_order( $order_id );

		if ( ! is_a( $order, 'WC_Order' ) ) {
			return [
				'success' => false,
				'error'   => __( 'Unable to find a matching order.', 'woocommerce-gateway-stripe' ),
			];
		}

		// A crafted id could retarget the Stripe API GETs below, so validate it before it enters the path.
		if ( '' !== $intent_id && ! WC_Stripe_Helper::is_valid_stripe_id( $intent_id, [ 'pi', 'seti' ] ) ) {
			throw new Exception( __( "We're not able to process this request. Please try again later.", 'woocommerce-gateway-stripe' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		// The request-supplied intent could already belong to another order (BLIK/ACSS reuse it).
		// Lock the ownership check and the write so a concurrent request cannot double-link it.
		$is_lockable_intent = is_string( $intent_id ) && ( 0 === strpos( $intent_id, 'pi_' ) || 0 === strpos( $intent_id, 'seti_' ) );
		$lock_name          = $is_lockable_intent ? 'wc_stripe_intent_lock_' . $intent_id : '';
		$lock_owner         = $is_lockable_intent ? WC_Stripe_Option_Lock::acquire( $lock_name, 5 * MINUTE_IN_SECONDS ) : null;

		if ( $is_lockable_intent && null === $lock_owner ) {
			WC_Stripe_Logger::error(
				'Intent is being processed by another request.',
				[
					'intent_id' => $intent_id,
					'order_id'  => $order_id,
				]
			);
			throw new Exception( __( "We're not able to process this request. Please try again later.", 'woocommerce-gateway-stripe' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		try {
			if ( $is_lockable_intent && $this->is_intent_linked_to_another_order( $intent_id, $order ) ) {
				WC_Stripe_Logger::error(
					'Intent is already linked to another order.',
					[
						'intent_id' => $intent_id,
						'order_id'  => $order_id,
					]
				);
				throw new Exception( __( "We're not able to process this request. Please try again later.", 'woocommerce-gateway-stripe' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
			}

			return $this->update_locked_intent( $intent_id, $order, (bool) $save_payment_method, (string) $selected_upe_payment_type );
		} finally {
			if ( null !== $lock_owner ) {
				WC_Stripe_Option_Lock::release( $lock_name, $lock_owner );
			}
		}
	}

	/**
	 * Updates the Stripe intent and binds it to the order, under the per-intent lock update_intent() holds.
	 *
	 * @param string   $intent_id                 The intent id to update.
	 * @param WC_Order $order                     The order to bind it to.
	 * @param boolean  $save_payment_method       True if saving the payment method.
	 * @param string   $selected_upe_payment_type The selected UPE payment type, or empty string.
	 *
	 * @throws Exception If the update intent call returns with an error.
	 * @return array
	 */
	private function update_locked_intent( string $intent_id, WC_Order $order, bool $save_payment_method, string $selected_upe_payment_type ) {
		$order_id = $order->get_id();

		$order_helper = WC_Stripe_Order_Helper::get_instance();

		$selected_payment_type = '' !== $selected_upe_payment_type ? $selected_upe_payment_type : null;
		$intent                = $intent_id;
		$intent_to_validate    = $intent_id;
		if ( '' !== $intent_id ) {
			$intent             = $this->retrieve_intent( $intent_id ) ?? $intent_id;
			$intent_to_validate = $this->with_amount_reconciled_to_order( $intent, $order );
			if ( is_object( $intent_to_validate ) && empty( $intent_to_validate->error ) ) {
				// Releasing the stored intent must judge the new one exactly as validation does, or the
				// stored intent is kept and the new one is rejected for not being the order's.
				$this->maybe_release_stale_order_intent( $order, $intent_to_validate, $selected_payment_type );
			}
		}
		$order_helper->validate_intent_for_order( $order, $intent_to_validate, $selected_payment_type );

		$gateway  = $this->get_upe_gateway();
		$amount   = $order->get_total();
		$currency = $order->get_currency();
		$customer = new WC_Stripe_Customer( wp_get_current_user()->ID );

		// Guests get a new Stripe customer per attempt, but Stripe can't change an intent's customer,
		// so a retry must reuse the one the intent already has. The intent id comes from the request and
		// process_payment() does not bind it to this order, so only reuse the customer when the intent's
		// metadata order_key matches this order. That stops a foreign same-amount intent from pulling
		// another order's customer into this checkout.
		$intent_customer_id = '';
		if ( 0 === $customer->get_user_id()
			&& is_object( $intent )
			&& is_string( $intent->customer ?? null ) && '' !== $intent->customer
			&& hash_equals( $order->get_order_key(), (string) ( $intent->metadata->order_key ?? '' ) )
		) {
			$intent_customer_id = $intent->customer;
		}
		if ( '' !== $intent_customer_id ) {
			$customer->set_id( $intent_customer_id );
		} else {
			// The order controls the customer's required fields, so ensure it is included.
			$customer->update_or_create_customer( [], null, $order );
		}

		if ( $intent_id ) {
			$request = [
				'metadata'    => $gateway->get_metadata_from_order( $order ),
				'description' => WC_Stripe_Helper::get_payment_intent_description( $order ),
			];

			$is_setup_intent = substr( $intent_id, 0, 4 ) === 'seti';
			if ( ! $is_setup_intent ) {
				// These parameters are only supported for payment intents.
				$request['amount']   = WC_Stripe_Helper::get_stripe_amount( $amount, strtolower( $currency ) );
				$request['currency'] = strtolower( $currency );
			}

			if ( '' !== $selected_upe_payment_type ) {
				// Only update the payment_method_types if we have a reference to the payment type the customer selected.
				$request['payment_method_types'] = [ $selected_upe_payment_type ];
				if (
					WC_Stripe_UPE_Payment_Method_CC::STRIPE_ID === $selected_upe_payment_type &&
					in_array(
						WC_Stripe_UPE_Payment_Method_Link::STRIPE_ID,
						$gateway->get_upe_enabled_payment_method_ids(),
						true
					)
				) {
					$request['payment_method_types'] = [
						WC_Stripe_UPE_Payment_Method_CC::STRIPE_ID,
						WC_Stripe_UPE_Payment_Method_Link::STRIPE_ID,
					];
				}
				$order_helper->update_stripe_upe_payment_type( $order, $selected_upe_payment_type );
			}
			if ( '' === $intent_customer_id && ! empty( $customer ) && $customer->get_id() ) {
				$request['customer'] = $customer->get_id();
			}
			if ( $save_payment_method ) {
				$request['setup_future_usage'] = 'off_session';
			}

			$level3_data = $gateway->get_level3_data_from_order( $order );

			$endpoint = $this->intent_endpoint( $intent_id );
			$result   = WC_Stripe_API::request_with_level3_data(
				$request,
				"{$endpoint}/{$intent_id}",
				$level3_data,
				$order
			);

			if ( ! empty( $result->error ) ) {
				if ( 'payment_intent_unexpected_state' === $result->error->code ) {
					WC_Stripe_Logger::critical(
						'Error: Failed to update intent due to invalid operation',
						[
							'intent_id' => $intent_id,
							'order_id'  => $order_id,
							'error'     => $result->error,
						]
					);

					throw new Exception( __( "We're not able to process this request. Please try again later.", 'woocommerce-gateway-stripe' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
				}

				WC_Stripe_Logger::error(
					'Error: Failed to update Stripe intent',
					[
						'intent_id' => $intent_id,
						'order_id'  => $order_id,
						'error'     => $result->error,
					]
				);

				return [
					'success' => false,
					'error'   => $result->error->message,
				];
			}

			// Prevent any failures if updating the status of a subscription order.
			if ( ! $gateway->has_subscription( $order_id ) ) {
				$order->update_status( OrderStatus::PENDING, __( 'Awaiting payment.', 'woocommerce-gateway-stripe' ) );
			}
			$order->save();
			$order_helper->add_payment_intent_to_order( $intent_id, $order );
		}

		return [
			'success' => true,
		];
	}

	/**
	 * Whether the intent id is already stored on a different order (as a payment or setup intent).
	 *
	 * @param string   $intent_id The intent id from the request.
	 * @param WC_Order $order     The order being updated, excluded from the match.
	 * @return bool
	 */
	private function is_intent_linked_to_another_order( string $intent_id, WC_Order $order ): bool {
		$order_id = $order->get_id();

		$linked = WC_Stripe_Helper::get_order_by_intent_id( $intent_id );
		if ( $linked instanceof WC_Order && $linked->get_id() !== $order_id ) {
			return true;
		}

		if ( 0 === strpos( $intent_id, 'seti_' ) ) {
			$linked = WC_Stripe_Helper::get_order_by_setup_intent_id( $intent_id );
			if ( $linked instanceof WC_Order && $linked->get_id() !== $order_id ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Remembers a payment intent created for this shopper's checkout, so a later update can trust it belongs to the
	 * shopper.
	 *
	 * @param mixed $intent_id The created payment intent's ID.
	 * @return void
	 */
	private function remember_created_payment_intent( $intent_id ): void {
		if ( ! is_string( $intent_id ) || '' === $intent_id || ! WC()->session instanceof WC_Session ) {
			return;
		}

		$intent_ids   = $this->get_session_payment_intent_ids();
		$intent_ids[] = $intent_id;

		$intent_ids = array_slice( array_unique( $intent_ids ), -self::MAX_REMEMBERED_PAYMENT_INTENTS );
		WC()->session->set( self::CREATED_PAYMENT_INTENTS_SESSION_KEY, $intent_ids );
	}

	/**
	 * Returns the payment intents this shopper's checkout created, oldest first.
	 *
	 * @return string[]
	 */
	private function get_session_payment_intent_ids(): array {
		if ( ! WC()->session instanceof WC_Session ) {
			return [];
		}

		$intent_ids = WC()->session->get( self::CREATED_PAYMENT_INTENTS_SESSION_KEY, [] );

		if ( ! is_array( $intent_ids ) ) {
			return [];
		}

		return array_values( array_filter( $intent_ids, 'is_string' ) );
	}

	/**
	 * Returns the intent with its amount set to the order total, if the amount may be stale.
	 *
	 * A non-deferred intent keeps the cart total from when it was created, so a later shipping or coupon change makes
	 * it differ from the order. The update that follows sets the order total before confirmation. This applies only to
	 * an intent this session created and nobody has paid yet.
	 *
	 * @param stdClass|string $intent The retrieved intent, or its ID when it could not be retrieved.
	 * @param WC_Order        $order  The order being paid.
	 * @return stdClass|string
	 */
	private function with_amount_reconciled_to_order( $intent, WC_Order $order ) {
		if ( ! is_object( $intent )
			|| ! empty( $intent->error )
			|| 'payment_intent' !== ( $intent->object ?? '' )
			|| WC_Stripe_Intent_Status::REQUIRES_PAYMENT_METHOD !== ( $intent->status ?? '' )
			|| ! in_array( $intent->id ?? '', $this->get_session_payment_intent_ids(), true )
		) {
			return $intent;
		}

		$reconciled         = clone $intent;
		$reconciled->amount = WC_Stripe_Helper::get_stripe_amount( $order->get_total(), $order->get_currency() );

		return $reconciled;
	}

	/**
	 * Fetches a payment or setup intent the same way validate_intent_for_order() does.
	 *
	 * @param string $intent_id             The payment or setup intent ID.
	 * @param bool   $expand_payment_method Whether to expand the payment method on the fetched intent.
	 * @return stdClass|null The intent, an error object, or null.
	 */
	private function retrieve_intent( string $intent_id, bool $expand_payment_method = true ) {
		$query = $expand_payment_method ? '?expand[]=payment_method' : '';
		return WC_Stripe_API::retrieve( $this->intent_endpoint( $intent_id ) . "/{$intent_id}{$query}" );
	}

	/**
	 * Returns the API endpoint for an intent id. Setup intents start with `seti_`; everything else
	 * is a payment intent.
	 *
	 * @param string $intent_id The intent id.
	 * @return string The endpoint, `setup_intents` or `payment_intents`.
	 */
	private function intent_endpoint( string $intent_id ): string {
		return self::is_setup_intent( $intent_id ) ? 'setup_intents' : 'payment_intents';
	}

	/**
	 * Whether an intent id is a setup intent. Setup intents start with `seti_`.
	 *
	 * @param string $intent_id The intent id.
	 * @return bool
	 */
	private static function is_setup_intent( string $intent_id ): bool {
		return 0 === strpos( $intent_id, 'seti_' );
	}

	/**
	 * Releases the order's stored intent so a retry of a non-deferred payment can use a new one.
	 *
	 * Only when the new intent is unconfirmed, not linked to another order, and would pass
	 * validate_intent_for_order(), and the stored one took no money and is cancelled first,
	 * so the shopper cannot pay both.
	 *
	 * @param WC_Order    $order                 The order being paid.
	 * @param object      $new_intent            The intent submitted for this attempt.
	 * @param string|null $selected_payment_type The payment type the shopper selected, or null.
	 * @return void
	 */
	private function maybe_release_stale_order_intent( WC_Order $order, object $new_intent, ?string $selected_payment_type ): void {
		$order_helper    = WC_Stripe_Order_Helper::get_instance();
		$intent_id       = is_string( $new_intent->id ?? null ) ? $new_intent->id : '';
		$order_intent_id = $order_helper->get_stripe_intent_id( $order );
		if ( '' === $intent_id || ! is_string( $order_intent_id ) || '' === $order_intent_id || $order_intent_id === $intent_id ) {
			return;
		}

		$is_setup_intent = self::is_setup_intent( $intent_id );
		if ( self::is_setup_intent( $order_intent_id ) !== $is_setup_intent ) {
			return;
		}
		$endpoint = $this->intent_endpoint( $intent_id );

		if ( WC_Stripe_Intent_Status::REQUIRES_PAYMENT_METHOD !== ( $new_intent->status ?? '' ) ) {
			return;
		}
		$new_intent_order_key = $new_intent->metadata->order_key ?? '';
		if ( '' !== $new_intent_order_key && $new_intent_order_key !== $order->get_order_key() ) {
			return;
		}

		// The release cannot be undone, so an intent that validate_intent_for_order() will reject
		// must not cost the shopper the stored one (for example, a BLIK code still waiting for approval).
		if ( null === $selected_payment_type ) {
			$selected_payment_type = $order_helper->get_stripe_upe_payment_type( $order );
		}
		if ( ! empty( $selected_payment_type ) && ! in_array( $selected_payment_type, (array) ( $new_intent->payment_method_types ?? [] ), true ) ) {
			return;
		}
		if ( ! $is_setup_intent ) {
			$order_amount    = WC_Stripe_Helper::get_stripe_amount( $order->get_total(), $order->get_currency() );
			$intent_currency = $new_intent->currency ?? '';
			$intent_amount   = $new_intent->amount ?? null;
			if ( strtolower( $order->get_currency() ) !== $intent_currency || $intent_amount !== $order_amount ) {
				return;
			}
		}

		$old_intent = $this->retrieve_intent( $order_intent_id, false );
		if ( ! is_object( $old_intent ) || ! empty( $old_intent->error ) ) {
			return;
		}

		$old_status = $old_intent->status ?? '';
		if ( WC_Stripe_Intent_Status::CANCELED !== $old_status ) {
			// Keep intents that hold the shopper's money.
			$cancellable_statuses = [
				WC_Stripe_Intent_Status::REQUIRES_PAYMENT_METHOD,
				WC_Stripe_Intent_Status::REQUIRES_CONFIRMATION,
				WC_Stripe_Intent_Status::REQUIRES_ACTION,
			];
			if ( ! in_array( $old_status, $cancellable_statuses, true ) ) {
				return;
			}

			$cancelled_intent = WC_Stripe_API::request( [], "{$endpoint}/{$order_intent_id}/cancel" );
			if ( ! is_object( $cancelled_intent ) || ! empty( $cancelled_intent->error ) || WC_Stripe_Intent_Status::CANCELED !== ( $cancelled_intent->status ?? '' ) ) {
				return;
			}
		}

		$order_helper->delete_stripe_intent_id( $order );
		$order->save();

		WC_Stripe_Logger::info(
			'Replaced the stored intent on retry of a non-deferred payment',
			[
				'order_id'      => $order->get_id(),
				'old_intent_id' => $order_intent_id,
				'new_intent_id' => $intent_id,
			]
		);
	}

	/**
	 * Handle AJAX requests for creating a setup intent without confirmation for Stripe UPE.
	 *
	 * @since 5.6.0
	 * @version 9.4.0
	 *
	 * @return void
	 */
	public function init_setup_intent_ajax() {
		try {
			$is_nonce_valid = check_ajax_referer( 'wc_stripe_create_setup_intent_nonce', false, false );
			if ( ! $is_nonce_valid ) {
				throw new Exception( __( "We're not able to add this payment method. Please refresh the page and try again.", 'woocommerce-gateway-stripe' ) );
			}

			$payment_method_type = isset( $_POST['payment_method_type'] ) ? wc_clean( wp_unslash( $_POST['payment_method_type'] ) ) : '';

			wp_send_json_success( $this->init_setup_intent( $payment_method_type ), 200 );
		} catch ( Exception $e ) {
			// Send back error, so it can be displayed to the customer.
			wp_send_json_error(
				[
					'error' => [
						'message' => $e->getMessage(),
					],
				]
			);
		}
	}

	/**
	 * Creates a setup intent without confirmation.
	 *
	 * @since 5.6.0
	 * @version 9.4.0
	 *
	 * @param string|null $payment_method_type The type of payment method to use for the intent.
	 * @return array
	 * @throws Exception If customer for the current user cannot be read/found.
	 */
	public function init_setup_intent( $payment_method_type = null ) {
		// Resolve enabled methods before creating the customer so a rejected request creates no Stripe customer.
		$gateway                 = $this->get_upe_gateway();
		$enabled_payment_methods = array_values( array_filter( $gateway->get_upe_enabled_payment_method_ids(), [ $gateway, 'is_enabled_for_saved_payments' ] ) );
		if ( $payment_method_type ) {
			$enabled_payment_methods = in_array( $payment_method_type, $enabled_payment_methods, true ) ? [ $payment_method_type ] : [];
		}

		$enabled_payment_methods = array_values(
			array_filter(
				$enabled_payment_methods,
				function ( $payment_method_id ) use ( $gateway ) {
					$payment_method = $gateway->payment_methods[ $payment_method_id ] ?? null;
					return $payment_method && ! $payment_method->supports_deferred_intent();
				}
			)
		);

		if ( empty( $enabled_payment_methods ) ) {
			throw new Exception( __( 'Unable to process your request. Please reload the page and try again.', 'woocommerce-gateway-stripe' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		$user     = wp_get_current_user();
		$customer = new WC_Stripe_Customer( $user->ID );

		if ( ! $customer->get_id() ) {
			$customer_id = $customer->create_customer();
		} else {
			$customer_id = $customer->update_customer();
		}

		$request = [
			'customer'             => $customer_id,
			'confirm'              => 'false',
			'payment_method_types' => $enabled_payment_methods,
		];

		$request = $this->maybe_add_mandate_options( $request, $payment_method_type, true );

		$setup_intent = WC_Stripe_API::request( $request, 'setup_intents' );

		if ( ! empty( $setup_intent->error ) ) {
			throw new Exception( $setup_intent->error->message ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		return [
			'id'            => $setup_intent->id,
			'client_secret' => $setup_intent->client_secret,
		];
	}

	/**
	 * Handle AJAX request after authenticating payment at checkout.
	 *
	 * This function is used to update the order status after the user has
	 * been asked to authenticate their payment.
	 *
	 * This function is used for both:
	 * - regular checkout
	 * - Pay for Order page (in theory).
	 *
	 * @throws WC_Stripe_Exception
	 *
	 * @return void
	 */
	public function update_order_status_ajax() {
		$order_helper       = WC_Stripe_Order_Helper::get_instance();
		$order              = false;
		$order_id           = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : false;
		$processing_started = false;

		try {
			$is_nonce_valid = check_ajax_referer( 'wc_stripe_update_order_status_nonce', false, false );
			if ( ! $is_nonce_valid ) {
				throw new WC_Stripe_Exception( 'missing-nonce', __( 'CSRF verification failed.', 'woocommerce-gateway-stripe' ) );
			}

			$order = wc_get_order( $order_id );
			if ( ! $order instanceof WC_Order ) {
				throw new WC_Stripe_Exception( 'order_not_found', __( "We're not able to process this payment. Please try again later.", 'woocommerce-gateway-stripe' ) );
			}

			$intent_id          = $order_helper->get_intent_id_from_order( $order );
			$intent_id_received = isset( $_POST['intent_id'] ) ? wc_clean( wp_unslash( $_POST['intent_id'] ) ) : null;
			// A mismatch here is still untrusted POST data (order_id/intent_id), so it must not mutate
			// the order: no note, and no status change to failed below.
			if ( empty( $intent_id_received ) || $intent_id_received !== $intent_id ) {
				throw new WC_Stripe_Exception( 'invalid_intent_id', __( "We're not able to process this payment. Please try again later.", 'woocommerce-gateway-stripe' ) );
			}
			$this->validate_order_not_refunded_after_cancellation( $order );
			$save_payment_method = isset( $_POST['payment_method_id'] ) && ! empty( wc_clean( wp_unslash( $_POST['payment_method_id'] ) ) );

			$gateway = $this->get_upe_gateway();

			// A concurrent request (typically the deferred payment_intent.succeeded webhook) can
			// settle this order in parallel, which would complete it twice — duplicating stock
			// reduction, order notes, and emails. The status/redirect-processed guards catch a
			// request that already finished; the lock serializes against one still in flight.
			// Mirrors WC_Stripe_UPE_Payment_Gateway::process_upe_redirect_payment(). In every case
			// the customer is sent to the thank-you page.
			$already_settled = $order_helper->is_order_payment_settled( $order );

			if ( ! $already_settled ) {
				// lock_order_payment() returns true when another request already holds the lock.
				if ( $order_helper->lock_order_payment( $order ) ) {
					// Bail without unlocking — releasing the winner's lock would defeat the mutual exclusion.
					WC_Stripe_Logger::info( "Skipping update_order_status_ajax for order $order_id; order payment is already locked." );
				} else {
					// Re-check after taking the lock: a concurrent request may have
					// settled the order between the first check and the lock.
					$order = $this->get_fresh_order( $order );

					try {
						$this->validate_order_not_refunded_after_cancellation( $order );
						if ( $order_helper->is_order_payment_settled( $order ) ) {
							WC_Stripe_Logger::info( "Skipping update_order_status_ajax for order $order_id; order was settled by a concurrent request." );
						} else {
							$processing_started = true; // Past validation; only a Stripe-reported failure from here on may fail the order.
							try {
								$gateway->process_order_for_confirmed_intent( $order, $intent_id_received, $save_payment_method );
							} catch ( Throwable $e ) {
								// A failure after the charge must not show an error for a payment
								// that worked, or the shopper would pay again. The order status is not
								// enough on its own: a step that runs after the charge (saving the payment
								// method, a pre-order mark) can throw before the order is marked paid,
								// while Stripe has already taken the money. So also treat the payment as
								// done when the intent itself reports success at Stripe.
								$order = $this->get_fresh_order( $order );
								if (
									$order_helper->is_order_payment_settled( $order )
									|| $this->payment_was_captured_at_stripe( $gateway, $order, $intent_id_received )
								) {
									WC_Stripe_Logger::error(
										"Order $order_id was paid, but processing after the payment failed.",
										[ 'error_message' => $e->getMessage() ]
									);
									// The shopper was sent to the order-received page with no error, so
									// record the failure on the order for the merchant to follow up. The
									// error message stays in the log only: it can hold Stripe data, and
									// order notes are kept forever while logs expire.
									$order->add_order_note(
										__( 'Stripe took the payment, but a step after the charge failed. The payment was not charged again. Please review this order, and see the Stripe logs (WooCommerce > Status > Logs) for details.', 'woocommerce-gateway-stripe' )
									);
								} elseif ( $e instanceof WC_Stripe_Exception ) {
									throw $e;
								} else {
									// Unexpected error with the order still unpaid: show a message
									// instead of a fatal, and leave the order as it is.
									$processing_started = false;
									throw new WC_Stripe_Exception( $e->getMessage(), __( "We're not able to process this payment. Please try again later.", 'woocommerce-gateway-stripe' ) );
								}
							}
						}
					} finally {
						// This request owns the lock (we just acquired it above), so it must release it.
						$order_helper->unlock_order_payment( $order );
					}
				}
			}

			wp_send_json_success( [ 'return_url' => $gateway->get_return_url( $order ) ], 200 );
		} catch ( WC_Stripe_Payment_Cancelled_Exception $e ) {
			$order_helper->delete_stripe_upe_waiting_for_redirect( $order );
			$order_helper->remove_payment_awaiting_action( $order );

			// Customer-initiated cancellation (e.g. closed Klarna popup). Do not fail the
			// order — leave it retryable and return an error so the frontend can notify the customer.
			WC_Stripe_Logger::info(
				'Payment cancelled by customer via AJAX for order: ' . $order_id . '. Reason: ' . $e->getMessage()
			);
			wp_send_json_error(
				[
					'error' => [
						'message' => __( 'Your payment was cancelled. Please try again or use a different payment method.', 'woocommerce-gateway-stripe' ),
					],
				]
			);
		} catch ( WC_Stripe_Exception $e ) {
			wc_add_notice( $e->getLocalizedMessage(), 'error' );
			WC_Stripe_Logger::error(
				'Error updating order status.',
				[
					'order_id'      => $order_id,
					'error_message' => $e->getMessage(),
				]
			);

			if ( $order && $processing_started ) {
				// Only fail the order for failures raised during gateway processing; failures before that
				// (nonce/CSRF, order lookup, intent mismatch) act on untrusted POST data and must not fail
				// an order the caller may not own. Skip saving here; update_status() below persists it.
				$order_helper->remove_payment_awaiting_action( $order, false );
				$order->update_status( OrderStatus::FAILED );
			}

			// Send back error so it can be displayed to the customer.
			wp_send_json_error(
				[
					'error' => [
						'message' => $e->getLocalizedMessage(),
					],
				]
			);
		}
	}

	/**
	 * A completed automatic refund must not be undone by a delayed browser callback.
	 *
	 * @since 11.1.2
	 * @param WC_Order $order The order being confirmed.
	 * @throws WC_Stripe_Exception When payment processing has been closed.
	 */
	private function validate_order_not_refunded_after_cancellation( WC_Order $order ): void {
		if ( WC_Stripe_Order_Helper::get_instance()->is_refunded_after_cancellation( $order ) ) {
			throw new WC_Stripe_Exception( 'Order payment is no longer available for confirmation.', __( 'Payment processing failed. Please retry.', 'woocommerce-gateway-stripe' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}
	}

	/**
	 * Reloads an order from storage, bypassing the copy this request already holds, so a
	 * change a concurrent request made is visible (wc_get_order() would return the cached copy).
	 *
	 * @param WC_Order $order The order to reload.
	 * @return WC_Order The fresh order, or the given one if it could not be loaded.
	 */
	private function get_fresh_order( WC_Order $order ): WC_Order {
		clean_post_cache( $order->get_id() );
		if ( class_exists( \Automattic\WooCommerce\Caches\OrderCache::class ) ) {
			wc_get_container()->get( \Automattic\WooCommerce\Caches\OrderCache::class )->remove( $order->get_id() );
		}
		$fresh_order = wc_get_order( $order->get_id() );

		return $fresh_order instanceof WC_Order ? $fresh_order : $order;
	}

	/**
	 * Reports whether Stripe has already taken the money for this order's payment intent.
	 *
	 * The handler update_order_status_ajax() can catch a failure from a step that runs after the
	 * charge (saving the payment method, a pre-order mark) but before the order is marked paid. In that
	 * window the order still looks unpaid, so failing it here would ask the shopper to pay again
	 * even though Stripe captured or authorized the charge. A succeeded or requires_capture payment
	 * intent means the money is already taken.
	 *
	 * Only payment intents are checked. A setup intent moves no money, so a failure on that path
	 * cannot double-charge.
	 *
	 * @param WC_Stripe_UPE_Payment_Gateway $gateway   The gateway handling the order.
	 * @param WC_Order                      $order     The order being processed.
	 * @param string                        $intent_id The confirmed payment intent id from the request.
	 * @return bool
	 */
	private function payment_was_captured_at_stripe( $gateway, WC_Order $order, $intent_id ): bool {
		if ( empty( $intent_id ) || ! $gateway->is_payment_needed( $order->get_id() ) ) {
			return false;
		}

		$intent = WC_Stripe_API::retrieve( "payment_intents/$intent_id" );
		if ( ! is_object( $intent ) || is_wp_error( $intent ) || ! empty( $intent->error ) || ! isset( $intent->status ) ) {
			return false;
		}

		return in_array(
			$intent->status,
			[ WC_Stripe_Intent_Status::SUCCEEDED, WC_Stripe_Intent_Status::REQUIRES_CAPTURE ],
			true
		);
	}

	/**
	 * Handle AJAX request if error occurs while confirming intent.
	 * We will log the error and update the order.
	 *
	 * @throws WC_Stripe_Exception
	 *
	 * @return void
	 */
	public function update_failed_order_ajax() {
		$order     = false;
		$order_id  = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : null;
		$intent_id = isset( $_POST['intent_id'] ) ? wc_clean( wp_unslash( $_POST['intent_id'] ) ) : '';

		try {
			$is_nonce_valid = check_ajax_referer( 'wc_stripe_update_failed_order_nonce', false, false );
			if ( ! $is_nonce_valid ) {
				throw new WC_Stripe_Exception( 'missing-nonce', __( 'CSRF verification failed.', 'woocommerce-gateway-stripe' ) );
			}

			$order = wc_get_order( $order_id );

			$order_from_payment = WC_Stripe_Helper::get_order_by_intent_id( $intent_id );
			if ( ! $order_from_payment || $order_from_payment->get_id() !== $order_id ) {
				wp_send_json_error( __( 'Unable to verify your request. Please reload the page and try again.', 'woocommerce-gateway-stripe' ) );
			}

			// An error callback from an old checkout cannot change a hold or a terminal payment decision.
			if ( ! $order instanceof WC_Order || ! $order->has_status( [ OrderStatus::PENDING, OrderStatus::FAILED ] ) || WC_Stripe_Order_Helper::get_instance()->is_refunded_after_cancellation( $order ) || WC_Stripe_Order_Helper::get_instance()->is_stripe_status_final( $order ) ) {
				wp_send_json_error( __( 'Unable to verify your request. Please reload the page and try again.', 'woocommerce-gateway-stripe' ) );
			}

			if ( ! empty( $order_id ) && ! empty( $intent_id ) ) {
				$payment_needed = 0 < $order->get_total();
				$intent_error   = null;
				if ( $payment_needed ) {
					$intent       = WC_Stripe_API::retrieve( "payment_intents/$intent_id" );
					$intent_error = $intent->last_payment_error ?? $intent->error ?? null;
				} else {
					$intent       = WC_Stripe_API::retrieve( "setup_intents/$intent_id" );
					$intent_error = $intent->last_setup_error ?? $intent->error ?? null;
				}

				if ( ! empty( $intent_error ) ) {
					WC_Stripe_Logger::error( 'Error when processing payment: ' . $intent_error->message );
					throw new WC_Stripe_Exception(
						'The intent reports an error.',
						__( "We're not able to process this payment. Please try again later.", 'woocommerce-gateway-stripe' ) // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
					);
				}

				if ( $payment_needed ) {
					try {
						WC_Stripe_Order_Helper::get_instance()->validate_intent_for_order( $order, $intent, '' );
					} catch ( Exception $e ) {
						throw new WC_Stripe_Exception(
							'The payment intent does not match the order.',
							__( "We're not able to process this payment. Please try again later.", 'woocommerce-gateway-stripe' ) // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
						);
					}
				}

				// Use the last charge within the intent to proceed.
				$gateway = $this->get_gateway();
				$charge  = $gateway->get_latest_charge_from_intent( $intent );
				if ( ! empty( $charge ) ) {
					$gateway->process_response( $charge, $order );
				} else {
					// TODO: Add implementation for setup intents.
					$gateway->process_response( $intent, $order );
				}
				$gateway->save_intent_to_order( $order, $intent );
			}
		} catch ( WC_Stripe_Exception $e ) {
			// We are expecting an exception to be thrown here.
			wc_add_notice( $e->getLocalizedMessage(), 'error' );
			WC_Stripe_Logger::error(
				'Error updating failed order.',
				[
					'order_id'      => $order_id,
					'intent_id'     => $intent_id,
					'error_message' => $e->getMessage(),
				]
			);

			/**
			 * This action is documented in includes/compat/trait-wc-stripe-subscriptions.php.
			 */
			do_action( 'wc_gateway_stripe_process_payment_error', $e, $order );

			if ( $order ) {
				$order->update_status( OrderStatus::FAILED );
			}
		}

		wp_send_json_success();
	}

	/**
	 * Creates and confirm a payment intent with the given payment information.
	 * Used for dPE.
	 *
	 * @param array $payment_information The payment information needed for creating and confirming the intent.
	 *
	 * @throws WC_Stripe_Exception - If the create intent call returns with an error.
	 *
	 * @return stdClass
	 */
	public function create_and_confirm_payment_intent( $payment_information ) {
		// Throws a WC_Stripe_Exception if required information is missing.
		$required_params = [
			'amount',
			'currency',
			'customer',
			'level3',
			'metadata',
			'order',
			'save_payment_method_to_store',
			'shipping',
		];

		$non_empty_params = [];

		// The payment method is not required if we're using the confirmation token flow.
		if ( empty( $payment_information['confirmation_token'] ) ) {
			$required_params[] = 'payment_method';
			$required_params[] = 'capture_method';

			$non_empty_params[] = 'payment_method';
		}

		$instance_params = [ 'order' => 'WC_Order' ];

		$this->validate_payment_intent_required_params( $required_params, $non_empty_params, $instance_params, $payment_information );

		$order                 = $payment_information['order'];
		$selected_payment_type = $payment_information['selected_payment_type'];
		$payment_method_types  = $payment_information['payment_method_types'];
		$is_using_saved_token  = $payment_information['is_using_saved_payment_method'] ?? false;

		$request = $this->build_base_payment_intent_request_params( $payment_information );

		$request = array_merge(
			$request,
			[
				'amount'               => $payment_information['amount'],
				'confirm'              => 'true',
				'currency'             => $payment_information['currency'],
				'customer'             => $payment_information['customer'],
				'description'          => WC_Stripe_Helper::get_payment_intent_description( $order ),
				'metadata'             => $payment_information['metadata'],
				'payment_method_types' => $payment_method_types,
			]
		);

		if ( isset( $payment_information['statement_descriptor_suffix'] ) ) {
			$request['statement_descriptor_suffix'] = $payment_information['statement_descriptor_suffix'];
		}

		if ( isset( $payment_information['statement_descriptor'] ) ) {
			$request['statement_descriptor'] = $payment_information['statement_descriptor'];
		}

		if ( ! empty( $payment_information['payment_method_options'] ) ) {
			$request['payment_method_options'] = $payment_information['payment_method_options'];
		}

		// Using a saved token will also be confirmed immediately. For voucher and wallet payment methods type like Boleto, Oxxo, Multibanco, and Cash App we shouldn't confirm
		// the intent immediately as this is done on the front-end when displaying the voucher to the customer.
		// When the intent is confirmed, Stripe sends a webhook to the store which puts the order on-hold, which we only want to happen after successfully displaying the voucher.
		if ( ! $is_using_saved_token && $this->is_delayed_confirmation_required( $payment_method_types ) ) {
			$request['confirm'] = 'false';

			// When `confirm` is `false`, `return_url` and `mandate_data` are not accepted
			unset( $request['return_url'], $request['mandate_data'] );
		}

		// Under Optimized Checkout + PMC, let Stripe surface every eligible method from the merchant's
		// Payment Method Configuration (Dynamic Payment Methods) instead of the explicit list. The
		// eligibility decision is made in WC_Stripe_UPE_Payment_Gateway::prepare_payment_information_from_request(),
		// here we only apply it to the request.
		if ( ! empty( $payment_information['automatic_payment_methods'] ) ) {
			// DPM intents always include `card`, and Stripe rejects statement_descriptor on card-inclusive intents.
			unset( $request['payment_method_types'], $request['statement_descriptor'] );

			$request['automatic_payment_methods'] = [
				'enabled'         => 'true',
				'allow_redirects' => 'always',
			];

			// We should have a valid configuration ID, but we should check to make sure we don't create an invalid request.
			$payment_method_configuration_id = WC_Stripe_Payment_Method_Configurations::get_configuration_id();
			if ( null !== $payment_method_configuration_id ) {
				$request['payment_method_configuration'] = $payment_method_configuration_id;
			}

			// Mirror the client Payment Element's exclusion list so PMC methods the plugin doesn't support are never accepted by the intent.
			if ( ! empty( $payment_information['excluded_payment_method_types'] ) ) {
				$request['excluded_payment_method_types'] = $payment_information['excluded_payment_method_types'];
			}

			// allow_redirects => always with confirm => true requires a return_url, which build_base_payment_intent_request_params() only sets for the single-redirect-method case.
			if ( empty( $request['return_url'] ) && ! empty( $payment_information['return_url'] ) ) {
				$request['return_url'] = $payment_information['return_url'];
			}
		}

		// Run the necessary filter to make sure mandate information is added when it's required.
		/** This filter is documented in includes/abstracts/abstract-wc-stripe-payment-gateway.php. */
		$request = apply_filters(
			'wc_stripe_generate_create_intent_request',
			$request,
			$order,
			null // $prepared_source parameter is not necessary for adding mandate information.
		);

		$this->set_selected_payment_type_for_order( $order, $selected_payment_type );

		return WC_Stripe_API::request_with_level3_data(
			$request,
			'payment_intents',
			$payment_information['level3'],
			$order
		);
	}

	/**
	 * Adds mandate options to the request if required.
	 *
	 * @param array            $request              The request array to add the mandate options to.
	 * @param string|null      $payment_method_type  The type of payment method to use for the intent.
	 * @param bool             $is_setup_intent      Whether the request is for a setup intent.
	 * @param WC_Order|null    $order                The order object.
	 *
	 * @return array
	 */
	private function maybe_add_mandate_options( $request, $payment_method_type, $is_setup_intent = false, $order = null ) {
		if ( WC_Stripe_UPE_Payment_Method_ACSS::STRIPE_ID === $payment_method_type ) {
			$request['payment_method_options'] = [
				WC_Stripe_Payment_Methods::ACSS_DEBIT => [
					'mandate_options' => [
						'payment_schedule'     => 'combined',
						'interval_description' => __( 'Payments as per agreement', 'woocommerce-gateway-stripe' ),
						'transaction_type'     => 'personal',
					],
				],
			];

			// If it's a setup intent, add the CAD currency parameter.
			if ( $is_setup_intent ) {
				$request['payment_method_options'][ WC_Stripe_Payment_Methods::ACSS_DEBIT ]['currency'] = strtolower( WC_Stripe_Currency_Code::CANADIAN_DOLLAR );
			}
		}

		if ( WC_Stripe_Payment_Methods::CARD === $payment_method_type && $order && $is_setup_intent ) {
			// Run the necessary filter to make sure correct mandate information is added for recurring card payments for subscriptions.
			/** This filter is documented in includes/abstracts/abstract-wc-stripe-payment-gateway.php. */
			$request = apply_filters(
				'wc_stripe_generate_create_intent_request',
				$request,
				$order,
				null, // $prepared_source parameter is not necessary for adding mandate information.
				true // $is_setup_intent parameter is true for setup intents.
			);
		}

		return $request;
	}

	/**
	 * Updates and confirm a payment intent with the given payment information.
	 * Used for dPE.
	 *
	 * @param object $payment_intent       The payment intent to update.
	 * @param array $payment_information The payment information needed for creating and confirming the intent.
	 *
	 * @throws WC_Stripe_Exception - If any of the required information is missing.
	 *
	 * @return array
	 */
	public function update_and_confirm_payment_intent( $payment_intent, $payment_information ) {
		// Throws a WC_Stripe_Exception if required information is missing.
		$required_params = [
			'shipping',
			'selected_payment_type',
			'payment_method_types',
			'level3',
			'order',
			'save_payment_method_to_store',
		];

		// The payment method is not required if we're using the confirmation token flow.
		if ( empty( $payment_information['confirmation_token'] ) ) {
			$required_params[] = 'payment_method';
			$required_params[] = 'capture_method';
		}

		$instance_params = [ 'order' => 'WC_Order' ];

		$this->validate_payment_intent_required_params( $required_params, [], $instance_params, $payment_information );

		$request = $this->build_base_payment_intent_request_params( $payment_information );

		$order = $payment_information['order'];

		// Note: statement_descriptor and statement_descriptor_suffix are intentionally
		// NOT forwarded here. The Stripe /confirm endpoint does not accept these
		// parameters — they can only be set at PaymentIntent creation time.

		// Run the necessary filter to make sure mandate information is added when it's required.
		/** This filter is documented in includes/abstracts/abstract-wc-stripe-payment-gateway.php. */
		$request = apply_filters(
			'wc_stripe_generate_create_intent_request',
			$request,
			$order,
			null // $prepared_source parameter is not necessary for adding mandate information.
		);

		$this->set_selected_payment_type_for_order( $order, $payment_information['selected_payment_type'] );

		return WC_Stripe_API::request_with_level3_data(
			$request,
			"payment_intents/{$payment_intent->id}/confirm",
			$payment_information['level3'],
			$order
		);
	}

	/**
	 * Persists the payment type the customer selected to the order, if there is one.
	 *
	 * Must be called before the intent request: WC_Stripe_API::request_with_level3_data() reads
	 * this meta to exclude non-card methods from level3 data. Saved immediately so parallel
	 * requests (e.g. webhooks fired by the confirmation) read the type from the database rather
	 * than an empty value.
	 *
	 * @param WC_Order $order                 The order being paid.
	 * @param mixed    $selected_payment_type The payment type the customer selected, or '' if unknown.
	 * @return void
	 */
	private function set_selected_payment_type_for_order( WC_Order $order, $selected_payment_type ) {
		if ( ! is_string( $selected_payment_type ) || '' === $selected_payment_type ) {
			return;
		}

		WC_Stripe_Order_Helper::get_instance()->update_stripe_upe_payment_type( $order, $selected_payment_type );
		$order->save_meta_data();
	}

	/**
	 * Determines if the request contains all the required params for creating or updating a payment intent.
	 *
	 * @param array $required_params The required parameters for the payment intent.
	 * @param array $non_empty_params The parameters that must not contain an empty value.
	 * @param array $instance_params The parameters that must be of a specific type.
	 * @param array $payment_information The payment information to be validated.
	 * @return void
	 * @throws WC_Stripe_Exception
	 */
	private function validate_payment_intent_required_params( $required_params, $non_empty_params, $instance_params, $payment_information ) {
		$missing_params = [];
		foreach ( $required_params as $param ) {
			// Check if they're set. Some can be null.
			if ( ! array_key_exists( $param, $payment_information ) ) {
				$missing_params[] = $param;
			}
		}

		// Some params must not contain an empty value.
		foreach ( $non_empty_params as $param ) {
			if ( empty( $payment_information[ $param ] ) ) {
				$missing_params[] = $param;
			}
		}

		$shopper_error_message = __( 'There was a problem processing the payment.', 'woocommerce-gateway-stripe' );

		// Bail out if we're missing required information.
		if ( ! empty( $missing_params ) ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace
			$calling_method = debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 2 )[1]['function'] ?? '';
			throw new WC_Stripe_Exception(
				sprintf(
					'The information for creating and confirming the intent is missing the following data: %s. Payment information received: %s. Calling method: %s',
					implode( ', ', $missing_params ), // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
					wp_json_encode( $payment_information ),
					$calling_method // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
				),
				$shopper_error_message // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
			);
		}

		// Check if the instance params are of the correct type.
		foreach ( $instance_params as $param => $type ) {
			if ( ! is_a( $payment_information[ $param ], $type ) ) {
				throw new WC_Stripe_Exception(
					sprintf(
						'The provided value for the "%s" parameter is not a %s.',
						$param, // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
						$type // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
					),
					__( 'Please reach out to us if the problem persists.', 'woocommerce-gateway-stripe' ) // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
				);
			}
		}
	}

	/**
	 * Builds the base request parameters for creating/updating and confirming a payment intent.
	 *
	 * @param array $payment_information The payment information needed for creating/updating and confirming the intent.
	 *
	 * @return array The request parameters for creating/updating and confirming a payment intent.
	 */
	private function build_base_payment_intent_request_params( $payment_information ) {
		$selected_payment_type = $this->get_upe_gateway()->get_selected_payment_type_from_info( $payment_information );

		$payment_method_types = $payment_information['payment_method_types'];

		$request = [
			'shipping' => $payment_information['shipping'],
		];

		$is_using_confirmation_token = ! empty( $payment_information['confirmation_token'] );
		if ( $is_using_confirmation_token ) {
			$request['confirmation_token'] = $payment_information['confirmation_token'];
			// The token can charge a different type than the one selected in the checkout request.
			if ( 'manual' === ( $payment_information['capture_method'] ?? null ) ) {
				$request['capture_method'] = 'manual';
			}
		} else {
			$request['payment_method'] = $payment_information['payment_method'];
			$request['capture_method'] = $payment_information['capture_method'];

		}

		// For Stripe Link & SEPA with deferred intent UPE, we must create mandate to acknowledge that terms have been shown to customer.
		if ( ! $is_using_confirmation_token && $this->is_mandate_data_required( $selected_payment_type ) ) {
			$request = WC_Stripe_Helper::add_mandate_data( $request );
		}

		$request = $this->maybe_add_mandate_options( $request, $payment_information['selected_payment_type'] );

		// Without this, an intent confirmed with a return_url (the Dynamic
		// Payment Methods shape) gets a hosted-page redirect_to_url next
		// action for 3DS instead of the SDK one the client renders as the
		// on-page modal.
		if ( isset( $payment_information['use_stripe_sdk'] ) ) {
			$request['use_stripe_sdk'] = $payment_information['use_stripe_sdk'];
		}

		// Does not set the return URL if the request needs redirection.
		if ( $this->request_needs_redirection( $payment_method_types ) ) {
			$request['return_url'] = $payment_information['return_url'];
		}

		// If the customer is saving the payment method to the store or has a subscription, we should set the setup_future_usage to off_session.
		// Only exceptions are when using a confirmation token or manual renewal is required.
		// For confirmations tokens, the setup_future_usage is set within the payment method.
		$payment_method                 = WC_Stripe_UPE_Payment_Gateway::get_payment_method_instance( $selected_payment_type );
		$has_auto_renewing_subscription = ! empty( $payment_information['has_subscription'] ) && ! $this->is_manual_renewal_required( $payment_method->is_reusable() );
		if ( ! $is_using_confirmation_token && ( $payment_information['save_payment_method_to_store'] || $has_auto_renewing_subscription ) ) {
			$request['setup_future_usage'] = 'off_session';
		}

		// BLIK requires additional information in the payment method options.
		if ( WC_Stripe_Payment_Methods::BLIK === $selected_payment_type && isset( $payment_information['payment_method_options'] ) ) {
			$request['payment_method_options'] = $payment_information['payment_method_options'];
		}

		return $request;
	}

	/**
	 * Determines if mandate data is required for deferred intent UPE payment.
	 *
	 * A mandate must be provided before a deferred intent UPE payment can be processed.
	 * This applies to SEPA, Bancontact, iDeal, Sofort, Cash App, Link payment methods,
	 * ACH, ACSS Debit and BACS.
	 * https://docs.stripe.com/payments/finalize-payments-on-the-server
	 *
	 * @param string $selected_payment_type         The name of the selected UPE payment type.
	 * @param bool   $is_using_saved_payment_method Option. True if the customer is using a saved payment method, false otherwise.
	 *
	 * @return bool True if a mandate must be shown and acknowledged by customer before deferred intent UPE payment can be processed, false otherwise.
	 */
	public function is_mandate_data_required( $selected_payment_type, $is_using_saved_payment_method = false ) {
		$payment_methods_with_mandates = [
			WC_Stripe_Payment_Methods::ACH,
			WC_Stripe_Payment_Methods::ACSS_DEBIT,
			WC_Stripe_Payment_Methods::AMAZON_PAY,
			WC_Stripe_Payment_Methods::BACS_DEBIT,
			WC_Stripe_Payment_Methods::BECS_DEBIT,
			WC_Stripe_Payment_Methods::SEPA_DEBIT,
			WC_Stripe_Payment_Methods::BANCONTACT,
			WC_Stripe_Payment_Methods::IDEAL,
			WC_Stripe_Payment_Methods::SOFORT,
			WC_Stripe_Payment_Methods::LINK,
		];
		if ( in_array( $selected_payment_type, $payment_methods_with_mandates, true ) ) {
			return true;
		}

		return WC_Stripe_Payment_Methods::CARD === $selected_payment_type && in_array( WC_Stripe_Payment_Methods::LINK, $this->get_upe_gateway()->get_upe_enabled_payment_method_ids(), true );
	}

	/**
	 * Creates and confirm a setup intent with the given payment method ID.
	 *
	 * @param array $payment_information The payment information to be used for the setup intent.
	 *
	 * @throws WC_Stripe_Exception If the create intent call returns with an error.
	 *
	 * @return stdClass
	 */
	public function create_and_confirm_setup_intent( $payment_information ) {
		$request = [
			'payment_method'       => $payment_information['payment_method'],
			'payment_method_types' => $payment_information['payment_method_types'] ?? [ $payment_information['selected_payment_type'] ],
			'customer'             => $payment_information['customer'],
			'confirm'              => 'true',
			'return_url'           => $payment_information['return_url'],
		];

		if ( isset( $payment_information['use_stripe_sdk'] ) ) {
			$request['use_stripe_sdk'] = $payment_information['use_stripe_sdk'];
		}

		// SEPA setup intents require mandate data.
		if ( $this->is_mandate_data_required( $payment_information['selected_payment_type'] ) ) {
			$request = WC_Stripe_Helper::add_mandate_data( $request );
		}

		$request = $this->maybe_add_mandate_options( $request, $payment_information['selected_payment_type'], true, $payment_information['order'] ?? null );

		// For voucher payment methods type like Boleto, Oxxo, Multibanco, and Cash App, we shouldn't confirm the intent immediately as this is done on the front-end when displaying the voucher to the customer.
		// When the intent is confirmed, Stripe sends a webhook to the store which puts the order on-hold, which we only want to happen after successfully displaying the voucher.
		if ( $this->is_delayed_confirmation_required( $request['payment_method_types'] ) ) {
			$request['confirm'] = 'false';
		}

		// Removes the return URL if the request doesn't need redirection.
		if ( ! $this->request_needs_redirection( $request['payment_method_types'] ) ) {
			unset( $request['return_url'] );
		}

		$setup_intent = WC_Stripe_API::request( $request, 'setup_intents' );

		if ( ! empty( $setup_intent->error ) ) {
			throw new WC_Stripe_Exception( print_r( $setup_intent->error, true ), $setup_intent->error->message ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		return $setup_intent;
	}

	/**
	 * Handle AJAX requests for creating and confirming a setup intent.
	 *
	 * @throws Exception If the AJAX request is missing the required data or if there's an error creating and confirming the setup intent.
	 *
	 * @return void
	 */
	public function create_and_confirm_setup_intent_ajax() {
		$wc_add_payment_method_rate_limit_id = 'add_payment_method_' . get_current_user_id();

		try {
			// similar rate limiter is present in WC Core, but it's executed on page submission (and not on AJAX calls).
			if ( WC_Rate_Limiter::retried_too_soon( $wc_add_payment_method_rate_limit_id ) ) {
				throw new WC_Stripe_Exception( 'Failed to save payment method.', __( 'You cannot add a new payment method so soon after the previous one.', 'woocommerce-gateway-stripe' ) );
			}

			$is_nonce_valid = check_ajax_referer( 'wc_stripe_create_and_confirm_setup_intent_nonce', false, false );
			if ( ! $is_nonce_valid ) {
				throw new WC_Stripe_Exception( 'Invalid nonce.', __( 'Unable to verify your request. Please refresh the page and try again.', 'woocommerce-gateway-stripe' ) );
			}

			/**
			 * Filter to validate captcha for create and confirm setup intent requests.
			 * Can be used by third-party plugins to add captcha validation.
			 *
			 * @since 10.1.0
			 * @param bool $is_captcha_valid True if the captcha is valid, false otherwise. Default is true.
			 */
			$is_captcha_valid = apply_filters( 'wc_stripe_is_valid_create_and_confirm_setup_intent_captcha', true );
			if ( ! $is_captcha_valid ) {
				throw new WC_Stripe_Exception( 'captcha_invalid', __( 'Captcha verification failed. Please try again.', 'woocommerce-gateway-stripe' ) );
			}

			$payment_method = sanitize_text_field( wp_unslash( $_POST['wc-stripe-payment-method'] ?? '' ) );
			$payment_type   = sanitize_text_field( wp_unslash( $_POST['wc-stripe-payment-type'] ?? WC_Stripe_Payment_Methods::CARD ) );
			if ( ! $payment_method ) {
				throw new WC_Stripe_Exception( 'Payment method missing from request.', __( "We're not able to add this payment method. Please refresh the page and try again.", 'woocommerce-gateway-stripe' ) );
			}

			// Determine the customer managing the payment methods, create one if we don't have one already.
			$user = wp_get_current_user();
			// This page is only accessible to logged in users.
			if ( ! $user->ID ) {
				throw new WC_Stripe_Exception( 'User not found.', __( "We're not able to add this payment method. Please refresh the page and try again.", 'woocommerce-gateway-stripe' ) );
			}
			$customer = new WC_Stripe_Customer( $user->ID );

			// Manually create the payment information array to create & confirm the setup intent.
			$payment_information = [
				'payment_method'        => $payment_method,
				'customer'              => $customer->update_or_create_customer( [], WC_Stripe_Customer::CUSTOMER_CONTEXT_ADD_PAYMENT_METHOD ),
				'selected_payment_type' => $payment_type,
				'return_url'            => wc_get_account_endpoint_url( 'payment-methods' ),
				'use_stripe_sdk'        => 'true', // We want the user to complete the next steps via the JS elements. ref https://docs.stripe.com/api/setup_intents/create#create_setup_intent-use_stripe_sdk
			];

			// If the user has requested to update all their subscription payment methods, add a query arg to the return URL so we can handle that request upon return.
			if ( ! empty( $_POST['update_all_subscription_payment_methods'] ) ) {
				$payment_information['return_url'] = add_query_arg( "wc-stripe-{$payment_type}-update-all-subscription-payment-methods", 'true', $payment_information['return_url'] );
			}

			$setup_intent = $this->create_and_confirm_setup_intent( $payment_information );

			if ( empty( $setup_intent->status ) || ! in_array( $setup_intent->status, WC_Stripe_Intent_Status::SUCCESSFUL_SETUP_INTENT_STATUSES, true ) ) {
				throw new WC_Stripe_Exception( 'Response from Stripe: ' . print_r( $setup_intent, true ), __( 'There was an error adding this payment method. Please refresh the page and try again', 'woocommerce-gateway-stripe' ) );
			}

			wp_send_json_success(
				[
					'status'        => $setup_intent->status,
					'id'            => $setup_intent->id,
					'client_secret' => $setup_intent->client_secret,
					'next_action'   => $setup_intent->next_action,
					'payment_type'  => $payment_type,
					'return_url'    => rawurlencode( $payment_information['return_url'] ),
				],
				200
			);
		} catch ( WC_Stripe_Exception $e ) {
			WC_Stripe_Logger::error( 'Failed to create and confirm setup intent.', [ 'error_message' => $e->getMessage() ] );

			/**
			 * Filter the rate limit delay after a failure adding a payment method.
			 *
			 * @since 9.7.0
			 *
			 * @param int $rate_limit_delay The rate limit delay in seconds.
			 * @param WC_Stripe_Exception $e The exception that occurred.
			 */
			$rate_limit_delay = apply_filters( 'wc_stripe_add_payment_method_on_error_rate_limit_delay', 10, $e );

			WC_Rate_Limiter::set_rate_limit( $wc_add_payment_method_rate_limit_id, $rate_limit_delay );

			// Send back error so it can be displayed to the customer.
			wp_send_json_error(
				[
					'error' => [
						'message' => $e->getLocalizedMessage(),
					],
				]
			);
		}
	}

	/**
	 * Confirms the change payment method request for a subscription.
	 *
	 * This creates the payment method token from the setup intent.
	 *
	 * This function is used to confirm the change payment method request for a subscription after the user has been asked to authenticate their payment (eg 3D-Secure).
	 * It is initiated from the subscription change payment method page.
	 *
	 * @return void
	 */
	public function confirm_change_payment_from_setup_intent_ajax() {
		$subscription_id = absint( $_POST['order_id'] ?? false );

		try {
			$is_nonce_valid = check_ajax_referer( 'wc_stripe_update_order_status_nonce', false, false );

			if ( ! $is_nonce_valid ) {
				throw new WC_Stripe_Exception( 'missing-nonce', __( 'CSRF verification failed.', 'woocommerce-gateway-stripe' ) );
			}

			if ( ! function_exists( 'wcs_is_subscription' ) || ! class_exists( 'WC_Subscriptions_Change_Payment_Gateway' ) ) {
				throw new WC_Stripe_Exception( 'subscriptions_not_found', __( "We're not able to process this subscription change payment request payment. Please try again later.", 'woocommerce-gateway-stripe' ) );
			}

			$subscription = $subscription_id ? wcs_get_subscription( $subscription_id ) : false;

			if ( ! $subscription ) {
				throw new WC_Stripe_Exception( 'subscription_not_found', __( "We're not able to process this subscription change payment request payment. Please try again later.", 'woocommerce-gateway-stripe' ) );
			}

			// Verify the current user owns this subscription.
			if ( $subscription->get_user_id() !== get_current_user_id() ) {
				throw new WC_Stripe_Exception( 'unauthorized', __( 'You do not have permission to update this subscription.', 'woocommerce-gateway-stripe' ) );
			}

			$setup_intent_id = ( isset( $_POST['intent_id'] ) && is_string( $_POST['intent_id'] ) ) ? sanitize_text_field( wp_unslash( $_POST['intent_id'] ) ) : null;

			if ( empty( $setup_intent_id ) ) {
				throw new WC_Stripe_Exception( 'intent_not_found', __( "We're not able to process this subscription change payment request payment. Please try again later.", 'woocommerce-gateway-stripe' ) );
			}

			$gateway             = $this->get_upe_gateway();
			$setup_intent_result = new stdClass();
			$token               = $gateway->create_token_from_setup_intent( $setup_intent_id, $subscription->get_user(), $subscription, $setup_intent_result );

			if ( ! $token ) {
				throw new WC_Stripe_Exception( 'token_creation_failed', __( "We can't process your payment method change at this time. Please try again later.", 'woocommerce-gateway-stripe' ) );
			}

			$notice = __( 'Payment method updated.', 'woocommerce-gateway-stripe' );

			// Manually update the payment method for the subscription now that we have confirmed the payment method.
			WC_Subscriptions_Change_Payment_Gateway::update_payment_method( $subscription, $token->get_gateway_id() );

			// Match the customer the setup intent was created on via get_customer_id_for_order() (subscription first,
			// then user), which owns the new card.
			$gateway->set_customer_id_for_subscription( $subscription, (string) $gateway->get_stripe_customer_id( $subscription ) );
			$gateway->set_payment_method_id_for_subscription( $subscription, $token->get_token() );

			if ( $setup_intent_id === $subscription->get_meta( '_wc_stripe_billing_update_intent' ) ) {
				$intent                   = $setup_intent_result->setup_intent ?? null;
				$payment_method           = $setup_intent_result->payment_method ?? null;
				$intent_payment_method_id = $intent->payment_method ?? null;
				if ( ! isset( $intent, $payment_method ) ) {
					// Older gateway overrides may return a token without exposing the Stripe responses.
					$intent                   = WC_Stripe_API::retrieve( 'setup_intents/' . $setup_intent_id . '?expand[]=payment_method' );
					$payment_method           = $intent->payment_method ?? null;
					$intent_payment_method_id = $payment_method->id ?? null;
				}
				if ( ! is_object( $payment_method ) ) {
					WC_Stripe_Logger::error(
						'Could not load billing details after a subscription payment method change.',
						[
							'subscription_id' => $subscription_id,
							'setup_intent_id' => $setup_intent_id,
						]
					);
					wc_add_notice( __( 'Your payment method was updated, but the billing details could not be saved.', 'woocommerce-gateway-stripe' ), 'notice' );
				} elseif ( WC_Stripe_Intent_Status::SUCCEEDED === ( $intent->status ?? null ) && $token->get_token() === $intent_payment_method_id && $token->get_token() === ( $payment_method->id ?? null ) ) {
					$gateway->update_subscription_billing_details( $subscription, $payment_method );
					$subscription->delete_meta_data( '_wc_stripe_billing_update_intent' );
					$subscription->save_meta_data();
				}
			}

			// Update the saved token details to capture the current details for display purposes.
			// Errors are intentionally ignored as the changes are cosmetic and don't impact renewals.
			if ( ! WC_Stripe_Express_Checkout_Helper::replace_subscription_payment_token( $subscription, $token->get_token() ) ) {
				WC_Stripe_Logger::error( 'Could not re-associate the saved token after 3DS change-payment for subscription: ' . $subscription_id );
			}

			// Check if the subscription has the delayed update all flag and attempt to update all subscriptions after the intent has been confirmed. If successful, display the "updated all subscriptions" notice.
			if ( WC_Subscriptions_Change_Payment_Gateway::will_subscription_update_all_payment_methods( $subscription ) && WC_Subscriptions_Change_Payment_Gateway::update_all_payment_methods_from_subscription( $subscription, $token->get_gateway_id() ) ) {
				$notice = __( 'Payment method updated for all your current subscriptions.', 'woocommerce-gateway-stripe' );
			}

			wc_add_notice( $notice );
			wp_send_json_success(
				[
					'return_url' => $subscription->get_view_order_url(),
				],
				200
			);
		} catch ( WC_Stripe_Exception $e ) {
			WC_Stripe_Logger::error(
				'Change subscription payment method error.',
				[
					'subscription_id' => $subscription_id,
					'error_message'   => $e->getMessage(),
				]
			);
			wp_send_json_error(
				[
					'error' => [
						'message' => $e->getLocalizedMessage(),
					],
				]
			);
		}
	}

	/**
	 * Determines whether the request needs to redirect customer off-site to authorize payment.
	 * This is needed for the non-card UPE payment method (i.e. iDeal, giropay, etc.)
	 *
	 * @param array $payment_methods The list of payment methods used for the processing the payment.
	 *
	 * @return boolean True if the array consist of only one payment method and it isn't card, Boleto, Oxxo or Multibanco. False otherwise.
	 */
	private function request_needs_redirection( $payment_methods ) {
		return 1 === count( $payment_methods ) && ! in_array( $payment_methods[0], [ WC_Stripe_Payment_Methods::CARD, WC_Stripe_Payment_Methods::BOLETO, WC_Stripe_Payment_Methods::OXXO, WC_Stripe_Payment_Methods::MULTIBANCO, WC_Stripe_Payment_Methods::CASHAPP_PAY ] );
	}

	/**
	 * Determines whether the intent needs to be confirmed later.
	 *
	 * Some payment methods such as CashApp, Boleto, Oxxo and Multibanco require the payment to be confirmed later when
	 * displaying the voucher or QR code to the customer on the checkout or pay for order page.
	 *
	 * @param array $payment_methods The list of payment methods used for the processing the payment.
	 *
	 * @return boolean
	 */
	private function is_delayed_confirmation_required( $payment_methods ) {
		return ! empty( array_intersect( $payment_methods, WC_Stripe_Payment_Methods::DELAYED_CONFIRMATION_PAYMENT_METHODS ) );
	}

	/**
	 * Check if manual renewal is required for the payment method.
	 *
	 * @param bool $is_payment_method_reusable Whether the payment method is reusable.
	 *
	 * @return bool
	 */
	private function is_manual_renewal_required( $is_payment_method_reusable ) {
		return ( ! $is_payment_method_reusable && WC_Stripe_Subscriptions_Helper::is_manual_renewal_enabled() )
			|| WC_Stripe_Subscriptions_Helper::is_manual_renewal_required();
	}
}
