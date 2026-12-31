<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Automattic\WooCommerce\Blocks\Package;
use Automattic\WooCommerce\Blocks\Domain\Services\CheckoutFields;
use Automattic\WooCommerce\Blocks\Utils\CartCheckoutUtils;
use Automattic\WooCommerce\StoreApi\StoreApi;
use Automattic\WooCommerce\StoreApi\Schemas\ExtendSchema;
use Automattic\WooCommerce\StoreApi\Schemas\V1\CheckoutSchema;
use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;

class WC_Stripe_Express_Checkout_Custom_Fields {
	/**
	 * Express checkout helper, used to gate processing to express checkout requests.
	 *
	 * @var WC_Stripe_Express_Checkout_Helper
	 */
	private $express_checkout_helper;

	/**
	 * Constructor.
	 *
	 * @param WC_Stripe_Express_Checkout_Helper|null $express_checkout_helper Helper; created on demand when omitted.
	 */
	public function __construct( $express_checkout_helper = null ) {
		$this->express_checkout_helper = $express_checkout_helper ?? new WC_Stripe_Express_Checkout_Helper();
	}

	/**
	 * Perform necessary setup steps for supporting custom checkout fields in express checkout,
	 * including registering space for the data in the Store API,
	 * and hooking into the action that will let us process the data and update the order.
	 *
	 * @return void
	 */
	public function init() {
		// Register our express checkout data as extended data, which will hold
		// custom checkout fielddata if present.
		$extend_schema = StoreApi::container()->get( ExtendSchema::class );
		$extend_schema->register_endpoint_data(
			[
				'endpoint'        => CheckoutSchema::IDENTIFIER,
				'namespace'       => 'wc-stripe/express-checkout',
				'schema_callback' => [ $this, 'get_custom_checkout_data_schema' ],
			]
		);

		// Update order based on extended data.
		add_action(
			'woocommerce_store_api_checkout_update_order_from_request',
			[ $this, 'process_custom_checkout_data' ],
			10,
			2
		);
	}

	/**
	 * Allow third-party to validate and add custom checkout data to
	 * express checkout orders for stores using classic, shortcode-based checkout.
	 *
	 * @param WC_Order $order The order to add custom checkout data to.
	 * @param WP_REST_Request $request The request object.
	 * @return void
	 */
	public function process_custom_checkout_data( $order, $request ) {
		// This hook fires for every Store API checkout, so skip non-express requests;
		// otherwise required custom fields would block normal block/classic orders.
		if ( ! $this->express_checkout_helper->is_express_checkout_context() ) {
			return;
		}

		$custom_checkout_data   = $this->get_custom_checkout_data_from_request( $request );
		$custom_checkout_fields = $this->get_custom_checkout_fields( 'classic' );

		// Check if the classic checkout shipping fields are in use and thus required.
		// If they are not in use, don't require them to be filled in.
		if ( ! $this->are_classic_shipping_fields_in_use( $request ) ) {
			$custom_checkout_fields = array_filter(
				$custom_checkout_fields,
				static function ( $field ) {
					return 'shipping' !== $field['location'];
				}
			);
		}

		$this->enforce_required_fields( $request, $custom_checkout_fields, $custom_checkout_data );

		$errors = new WP_Error();
		/**
		 * Allow third-party plugins to validate custom checkout data for express checkout orders.
		 *
		 * To be used as a stand-in for the `woocommerce_after_checkout_validation` action.
		 *
		 * @since 9.6.0
		 *
		 * @param array $custom_checkout_data The custom checkout data.
		 * @param WP_Error $errors The WP_Error object, for adding errors when validation fails.
		 */
		do_action( 'wc_stripe_express_checkout_after_checkout_validation', $custom_checkout_data, $errors );

		if ( $errors->has_errors() ) {
			$error_messages = implode( "\n", $errors->get_error_messages() );
			throw new RouteException( 'wc_stripe_express_checkout_invalid_data', $error_messages, 400 ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		// Persist entered values only when no handler is hooked to the action
		// below — hooked handlers own persistence, and writing from both sides
		// duplicates the meta row. Skip unregistered keys: the payload is
		// client-controlled and must not overwrite internal WC/Stripe meta.
		if ( ! has_action( 'wc_stripe_express_checkout_update_order_meta' ) ) {
			foreach ( $custom_checkout_data as $key => $value ) {
				if ( ! isset( $custom_checkout_fields[ $key ] ) ) {
					continue;
				}
				$order->update_meta_data( $key, $value );
			}
		}

		/**
		 * Allow third-party plugins to add custom checkout data for express checkout orders.
		 *
		 * To be used as a stand-in for the `woocommerce_checkout_update_order_meta` action.
		 *
		 * @since 9.6.0
		 *
		 * @param integer $order_id The order ID.
		 * @param array $custom_checkout_data The custom checkout data.
		 */
		do_action( 'wc_stripe_express_checkout_update_order_meta', $order->get_id(), $custom_checkout_data );
	}

	/**
	 * Refuse the order when the request leaves required classic custom fields unfilled.
	 *
	 * When enforcement doesn't apply to the request,
	 * {@see should_enforce_required_fields()}, the bypassed field keys are
	 * logged at debug level instead — the order completes without values the
	 * merchant marked required. Only enforcement is skipped; the caller's
	 * third-party validation and persistence hooks still run.
	 *
	 * @param WP_REST_Request $request The request object.
	 * @param array $custom_checkout_fields Classic custom checkout fields.
	 * @param array $custom_checkout_data Custom checkout data from the request.
	 * @return void
	 * @throws RouteException When a required field is left unfilled.
	 */
	private function enforce_required_fields( $request, $custom_checkout_fields, $custom_checkout_data ) {
		$required_field_errors = [];
		$missing_field_keys    = [];
		foreach ( $custom_checkout_fields as $key => $field ) {
			if ( $field['required'] && empty( $custom_checkout_data[ $key ] ) ) {
				$missing_field_keys[]    = $key;
				$required_field_errors[] = sprintf(
					/* translators: %s: field name */
					__( '%s is a required field.', 'woocommerce-gateway-stripe' ),
					// Labels are merchant-supplied and render unescaped in the Blocks notice,
					// so strip markup here rather than relying on either checkout to escape it.
					wp_strip_all_tags( empty( $field['label'] ) ? $key : $field['label'] )
				);
			}
		}

		if ( empty( $required_field_errors ) ) {
			return;
		}

		if ( ! $this->should_enforce_required_fields( $request ) ) {
			WC_Stripe_Logger::debug(
				'Skipped enforcing required classic custom fields for an express checkout order; the block checkout cannot render them.',
				[ 'missing_field_keys' => $missing_field_keys ]
			);
			return;
		}

		// Only the classic checkout form can collect these values, so a request
		// without the custom-data payload came from a page without that form
		// (e.g. product or cart), where the buyer has no way to fill the fields in.
		// The client turns this flag into a checkout link; the message stays plain text.
		$link_to_checkout = ! $this->request_has_custom_checkout_data( $request );
		$error_messages   = implode( "\n", $required_field_errors );
		/**
		 * Whether to log missing required custom fields during express checkout.
		 *
		 * @since 11.0.0
		 * @param bool $should_log Return false to disable this error log. Default true.
		 */
		if ( apply_filters( 'wc_stripe_express_checkout_log_missing_required_fields', true ) ) {
			WC_Stripe_Logger::error(
				'Missing required custom fields in express checkout.',
				[
					'missing_field_keys' => $missing_field_keys,
					'link_to_checkout'   => $link_to_checkout,
					'error_message'      => $error_messages,
				]
			);
		}
		// Only send the flag when set: older Store API versions array_filter() this data and would drop a false.
		throw new RouteException(
			'wc_stripe_express_checkout_missing_required_fields',
			$error_messages, // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
			400,
			$link_to_checkout ? [ 'link_to_checkout' => true ] : []
		);
	}

	/**
	 * Whether the request carries the express checkout custom-data payload.
	 *
	 * The client attaches the payload (even when empty) whenever a classic
	 * checkout form is present on the page, so its absence identifies flows
	 * started on pages where custom fields are not rendered.
	 *
	 * @param WP_REST_Request $request The request object.
	 * @return bool
	 */
	private function request_has_custom_checkout_data( $request ) {
		$extensions = $request->get_param( 'extensions' );
		return ! empty( $extensions['wc-stripe/express-checkout']['custom_checkout_data'] );
	}

	/**
	 * Whether the classic checkout's shipping fields are in use for the request.
	 *
	 * We need to match WooCommerce Core's behaviour for required shipping fields,
	 * where the shipping fields are only required when the shipping fields are expanded
	 * and the cart requires a shipping address.
	 *
	 * Only the classic checkout form sends the flag. Requests from pages without that form
	 * (e.g. product or cart) do not include the flag, in which case we fall back to the default
	 * state of the checkbox to match the classic checkout experience for shoppers.
	 *
	 * @param WP_REST_Request $request The request object.
	 * @return bool
	 */
	private function are_classic_shipping_fields_in_use( $request ): bool {
		$extensions                = $request->get_param( 'extensions' );
		$ship_to_different_address = $extensions['wc-stripe/express-checkout']['ship_to_different_address'] ?? null;
		if ( null === $ship_to_different_address ) {
			$ship_to_different_address = $this->is_ship_to_different_address_checked_by_default();
		}

		if ( true !== $ship_to_different_address ) {
			return false;
		}

		$cart = WC()->cart;
		return $cart instanceof WC_Cart && $cart->needs_shipping_address();
	}

	/**
	 * Whether WooCommerce renders the classic "Ship to a different address" checkbox as checked by default.
	 *
	 * Mirrors the logic in WooCommerce's `checkout/form-shipping.php` template.
	 *
	 * @return bool
	 */
	private function is_ship_to_different_address_checked_by_default(): bool {
		$checked = apply_filters(
			'woocommerce_ship_to_different_address_checked',
			'shipping' === get_option( 'woocommerce_ship_to_destination' ) ? 1 : 0
		);

		return is_scalar( $checked ) && '1' === (string) $checked;
	}

	/**
	 * Whether required classic custom fields should be enforced for this request.
	 *
	 * Enforce when the payload is present (the buyer was on a classic form) or the
	 * checkout page can render those fields. A block checkout renders none —
	 * third-party fields included, as they use the Additional Checkout Fields API
	 * that the Store API validates — so enforcing there would refuse every order.
	 *
	 * Block detection uses core's helper (`$post`-safe during a Store API request);
	 * it is semi-internal, so fall back to a page check when unavailable.
	 *
	 * @param WP_REST_Request $request The request object.
	 * @return bool
	 */
	private function should_enforce_required_fields( $request ) {
		if ( $this->request_has_custom_checkout_data( $request ) ) {
			return true;
		}

		if ( is_callable( [ CartCheckoutUtils::class, 'is_checkout_block_default' ] ) ) {
			return ! CartCheckoutUtils::is_checkout_block_default();
		}

		return ! has_block( 'woocommerce/checkout', wc_get_page_id( 'checkout' ) );
	}

	/**
	 * Get custom checkout data from the request object.
	 *
	 * To support custom fields in express checkout and classic checkout,
	 * we pass custom data as extended data, i.e. under extensions.
	 *
	 * @param WP_REST_Request $request The request object.
	 * @return array Custom checkout data.
	 */
	private function get_custom_checkout_data_from_request( $request ) {
		$extensions = $request->get_param( 'extensions' );
		if ( empty( $extensions ) ) {
			return [];
		}

		$custom_checkout_data_json = $extensions['wc-stripe/express-checkout']['custom_checkout_data'] ?? '';
		if ( empty( $custom_checkout_data_json ) ) {
			return [];
		}

		$custom_checkout_data = json_decode( $custom_checkout_data_json, true );
		if ( empty( $custom_checkout_data ) || ! is_array( $custom_checkout_data ) ) {
			return [];
		}

		// Perform basic sanitization before passing to actions.
		$sanitized_custom_checkout_data = [];
		$custom_checkout_fields         = $this->get_custom_checkout_fields( 'classic' );
		foreach ( $custom_checkout_data as $key => $value ) {
			$field_type                                       = $custom_checkout_fields[ $key ]['type'] ?? 'text';
			$sanitized_key                                    = sanitize_text_field( $key );
			$sanitized_value                                  = $this->get_sanitized_field_value( $value, $field_type );
			$sanitized_custom_checkout_data[ $sanitized_key ] = $sanitized_value;
		}

		return $sanitized_custom_checkout_data;
	}

	/**
	 * Perform basic sanitization on custom checkout field values, based on the field type.
	 *
	 * @param string $value The value to sanitize.
	 * @param string $type The type of the field.
	 * @return mixed The sanitized field value.
	 */
	private function get_sanitized_field_value( $value, $type ) {
		if ( '' === $value ) {
			return '';
		}

		switch ( $type ) {
			case 'checkbox':
				return empty( $value ) ? $value : 1;
			case 'multiselect':
				return implode( ', ', wc_clean( $value ) );
			case 'textarea':
				return wc_sanitize_textarea( $value );
			case 'email':
				return sanitize_email( $value );
			default:
				return wc_clean( $value );
		}
	}

	/**
	 * Get custom checkout data schema.
	 *
	 * @return array Custom checkout data schema.
	 */
	public function get_custom_checkout_data_schema() {
		return [
			'custom_checkout_data'      => [
				'type'        => [ 'string', 'null' ],
				'context'     => [],
				'arg_options' => [],
			],
			'ship_to_different_address' => [
				'type'        => [ 'boolean', 'null' ],
				'context'     => [],
				'arg_options' => [],
			],
		];
	}

	/**
	 * Retrieve custom checkout field IDs.
	 *
	 * @param string $context The context for the fields.
	 * @return array Custom checkout field IDs.
	 */
	public function get_custom_checkout_fields( $context = '' ) {
		// Block checkout page
		if ( has_block( 'woocommerce/checkout' ) || 'block' === $context ) {
			try {
				$checkout_fields = Package::container()->get( CheckoutFields::class );
				if ( ! $checkout_fields instanceof CheckoutFields ) {
					return [];
				}

				$block_custom_checkout_fields = [];
				$additional_fields            = $checkout_fields->get_additional_fields();
				foreach ( $additional_fields as $field_key => $field ) {
					$block_custom_checkout_fields[ $field_key ] = [
						'label'    => $field['label'] ?? '',
						'type'     => $field['type'] ?? 'text',
						'location' => $checkout_fields->get_field_location( $field_key ),
						'required' => $field['required'] ?? false,
					];
				}

				return $block_custom_checkout_fields;
			} catch ( Exception $e ) {
				return [];
			}
		}

		// Classic checkout page. This branch also feeds the cart/product merge below,
		// where the legacy field definitions apply even on block-based stores.
		if ( is_checkout() || 'classic' === $context ) {
			$classic_custom_checkout_fields = [];
			$standard_checkout_fields       = $this->get_standard_checkout_fields();
			$all_fields                     = WC()->checkout()->get_checkout_fields();

			if ( empty( $all_fields ) ) {
				return $classic_custom_checkout_fields;
			}

			foreach ( $all_fields as $fieldset => $fields ) {
				// Core only enforces account fields when creating an account, and the
				// express sheet can't collect any field in this fieldset — including
				// third-party additions — so never treat them as required.
				if ( 'account' === $fieldset ) {
					continue;
				}

				foreach ( $fields as $field_key => $field ) {
					if ( in_array( $field_key, $standard_checkout_fields, true ) ) {
						continue;
					}

					$classic_custom_checkout_fields[ $field_key ] = [
						'label'    => $field['label'] ?? '',
						'type'     => $field['type'] ?? 'text',
						'location' => $fieldset,
						'required' => $field['required'] ?? false,
					];
				}
			}

			return $classic_custom_checkout_fields;
		}

		if ( is_cart() || is_product() ) {
			return array_merge(
				$this->get_custom_checkout_fields( 'block' ),
				$this->get_custom_checkout_fields( 'classic' )
			);
		}

		return [];
	}

	/**
	 * Get standard checkout fields.
	 *
	 * @return array Standard checkout fields.
	 */
	private function get_standard_checkout_fields() {
		$default_address_fields  = WC()->countries->get_default_address_fields();
		$standard_billing_fields = array_map(
			function ( $field ) {
				return 'billing_' . $field;
			},
			array_keys( $default_address_fields )
		);

		$standard_shipping_fields = array_map(
			function ( $field ) {
				return 'shipping_' . $field;
			},
			array_keys( $default_address_fields )
		);

		$standard_checkout_fields = array_merge(
			$standard_billing_fields,
			$standard_shipping_fields,
			[ 'billing_phone', 'billing_email', 'order_comments' ]
		);

		return $standard_checkout_fields;
	}
}
