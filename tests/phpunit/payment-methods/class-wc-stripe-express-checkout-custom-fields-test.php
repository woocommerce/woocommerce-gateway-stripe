<?php

use Automattic\WooCommerce\Blocks\Package;
use Automattic\WooCommerce\Blocks\Domain\Services\CheckoutFields;
use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;

/**
 * These tests make assertions against class WC_Stripe_Express_Checkout_Custom_Fields.
 *
 * @package WooCommerce/Stripe/WC_Stripe_Express_Checkout_Custom_Fields
 *
 * Class WC_Stripe_Express_Checkout_Custom_Fields_Test
 */
class WC_Stripe_Express_Checkout_Custom_Fields_Test extends WP_UnitTestCase {
	/**
	 * Builds the class under test with the express-checkout-context check stubbed,
	 * since it depends on request globals absent in unit tests.
	 *
	 * @param bool $is_express_checkout_context Value the stubbed helper returns.
	 * @return WC_Stripe_Express_Checkout_Custom_Fields
	 */
	private function get_custom_fields_support( bool $is_express_checkout_context = true ) {
		$helper = $this->getMockBuilder( WC_Stripe_Express_Checkout_Helper::class )
			->disableOriginalConstructor()
			->onlyMethods( [ 'is_express_checkout_context' ] )
			->getMock();
		$helper->method( 'is_express_checkout_context' )->willReturn( $is_express_checkout_context );

		return new WC_Stripe_Express_Checkout_Custom_Fields( $helper );
	}

	public function test_get_custom_checkout_fields_classic() {
		$custom_checkout_fields = function ( $fields ) {
			$fields['billing']['billing_custom_field1']   = [
				'type'     => 'text',
				'label'    => 'Billing Custom Field 1',
				'required' => true,
			];
			$fields['shipping']['shipping_custom_field1'] = [
				'type'     => 'radio',
				'label'    => 'Shipping Custom Field 1',
				'required' => true,
			];
			$fields['order']['order_custom_field']        = [
				'type'     => 'select',
				'label'    => 'Order Custom Field',
				'required' => false,
			];
			return $fields;
		};

		$custom_billing_fields = function ( $fields ) {
			$fields['billing_custom_field2'] = [
				'type'     => 'textarea',
				'label'    => 'Billing Custom Field 2',
				'required' => true,
			];
			return $fields;
		};

		$custom_shipping_fields = function ( $fields ) {
			$fields['shipping_custom_field2'] = [
				'type'     => 'checkbox',
				'label'    => 'Shipping Custom Field 2',
				'required' => true,
			];
			return $fields;
		};

		add_filter( 'woocommerce_checkout_fields', $custom_checkout_fields );
		add_filter( 'woocommerce_billing_fields', $custom_billing_fields );
		add_filter( 'woocommerce_shipping_fields', $custom_shipping_fields );
		WC()->checkout()->checkout_fields = null;
		WC()->checkout()->get_checkout_fields();

		$custom_fields_support = $this->get_custom_fields_support();
		$fields                = $custom_fields_support->get_custom_checkout_fields( 'classic' );
		$this->assertCount( 5, $fields );
		$this->assertArrayHasKey( 'billing_custom_field1', $fields );
		$this->assertArrayHasKey( 'shipping_custom_field1', $fields );
		$this->assertArrayHasKey( 'order_custom_field', $fields );
		$this->assertArrayHasKey( 'billing_custom_field2', $fields );
		$this->assertArrayHasKey( 'shipping_custom_field2', $fields );

		$this->assertSame( 'text', $fields['billing_custom_field1']['type'] );
		$this->assertSame( 'radio', $fields['shipping_custom_field1']['type'] );
		$this->assertSame( 'select', $fields['order_custom_field']['type'] );
		$this->assertSame( 'textarea', $fields['billing_custom_field2']['type'] );
		$this->assertSame( 'checkbox', $fields['shipping_custom_field2']['type'] );

		$this->assertSame( 'billing', $fields['billing_custom_field1']['location'] );
		$this->assertSame( 'shipping', $fields['shipping_custom_field1']['location'] );
		$this->assertSame( 'order', $fields['order_custom_field']['location'] );
		$this->assertSame( 'billing', $fields['billing_custom_field2']['location'] );
		$this->assertSame( 'shipping', $fields['shipping_custom_field2']['location'] );

		$this->assertSame( 'Billing Custom Field 1', $fields['billing_custom_field1']['label'] );
		$this->assertSame( 'Shipping Custom Field 1', $fields['shipping_custom_field1']['label'] );
		$this->assertSame( 'Order Custom Field', $fields['order_custom_field']['label'] );
		$this->assertSame( 'Billing Custom Field 2', $fields['billing_custom_field2']['label'] );
		$this->assertSame( 'Shipping Custom Field 2', $fields['shipping_custom_field2']['label'] );

		$this->assertTrue( $fields['billing_custom_field1']['required'] );
		$this->assertTrue( $fields['shipping_custom_field1']['required'] );
		$this->assertFalse( $fields['order_custom_field']['required'] );
		$this->assertTrue( $fields['billing_custom_field2']['required'] );
		$this->assertTrue( $fields['shipping_custom_field2']['required'] );

		// Remove filters and reset checkout fields.
		remove_filter( 'woocommerce_checkout_fields', $custom_checkout_fields );
		remove_filter( 'woocommerce_billing_fields', $custom_billing_fields );
		remove_filter( 'woocommerce_shipping_fields', $custom_shipping_fields );
		WC()->checkout()->checkout_fields = null;
		WC()->checkout()->get_checkout_fields();
	}

	public function test_get_custom_checkout_fields_checkout_blocks() {
		woocommerce_register_additional_checkout_field(
			[
				'id'         => 'my-plugin/gov-id',
				'label'      => 'Government ID',
				'location'   => 'address',
				'attributes' => [],
			],
		);

		$custom_fields_support = $this->get_custom_fields_support();
		$fields                = $custom_fields_support->get_custom_checkout_fields( 'block' );
		$this->assertCount( 1, $fields );
		$this->assertArrayHasKey( 'my-plugin/gov-id', $fields );
		$this->assertSame( 'Government ID', $fields['my-plugin/gov-id']['label'] );
		$this->assertSame( 'address', $fields['my-plugin/gov-id']['location'] );
		$this->assertFalse( $fields['my-plugin/gov-id']['required'] );

		// Cleanup: remove the registered field.
		$checkout_fields = Package::container()->get( CheckoutFields::class );
		$checkout_fields->deregister_checkout_field( 'my-plugin/gov-id' );
	}

	/**
	 * Valid custom field data passes validation and is persisted on the order keyed by field ID.
	 *
	 * @return void
	 */
	public function test_process_custom_checkout_data_valid_data() {
		$custom_checkout_fields = function ( $fields ) {
			$fields['billing']['billing_custom_field1'] = [
				'type'     => 'text',
				'label'    => 'Billing Custom Field 1',
				'required' => true,
			];
			return $fields;
		};
		add_filter( 'woocommerce_checkout_fields', $custom_checkout_fields );
		WC()->checkout()->checkout_fields = null;
		WC()->checkout()->get_checkout_fields();

		$request = new \WP_REST_Request( 'POST', '/wc/stripe-ece/v1/test-request' );
		$request->set_param(
			'extensions',
			[
				'wc-stripe/express-checkout' => [
					'custom_checkout_data' => json_encode( [ 'billing_custom_field1' => 'test' ] ),
				],
			]
		);

		$order                 = WC_Helper_Order::create_order();
		$custom_fields_support = $this->get_custom_fields_support();

		// Assert no exceptions are thrown.
		try {
			$custom_fields_support->process_custom_checkout_data( $order, $request );
			$this->assertTrue( true );
		} catch ( Exception $e ) {
			$this->fail( 'Expected no exceptions to be thrown, but got: ' . $e->getMessage() );
		}

		// The entered value is saved on the order, not lost.
		$this->assertSame( 'test', $order->get_meta( 'billing_custom_field1' ) );

		// Remove filters and reset checkout fields.
		remove_filter( 'woocommerce_checkout_fields', $custom_checkout_fields );
		WC()->checkout()->checkout_fields = null;
		WC()->checkout()->get_checkout_fields();
	}

	/**
	 * Non-required custom field values are persisted on the order even when no third-party plugin hooks the stand-in action.
	 *
	 * @return void
	 */
	public function test_process_custom_checkout_data_persists_optional_values() {
		$custom_checkout_fields = function ( $fields ) {
			$fields['order']['order_custom_field'] = [
				'type'     => 'text',
				'label'    => 'Order Custom Field',
				'required' => false,
			];
			return $fields;
		};
		add_filter( 'woocommerce_checkout_fields', $custom_checkout_fields );
		WC()->checkout()->checkout_fields = null;
		WC()->checkout()->get_checkout_fields();

		$request = new \WP_REST_Request( 'POST', '/wc/stripe-ece/v1/test-request' );
		$request->set_param(
			'extensions',
			[
				'wc-stripe/express-checkout' => [
					'custom_checkout_data' => json_encode( [ 'order_custom_field' => 'gift wrap please' ] ),
				],
			]
		);

		$order                 = WC_Helper_Order::create_order();
		$custom_fields_support = $this->get_custom_fields_support();
		$custom_fields_support->process_custom_checkout_data( $order, $request );

		$this->assertSame( 'gift wrap please', $order->get_meta( 'order_custom_field' ) );

		// Remove filters and reset checkout fields.
		remove_filter( 'woocommerce_checkout_fields', $custom_checkout_fields );
		WC()->checkout()->checkout_fields = null;
		WC()->checkout()->get_checkout_fields();
	}

	/**
	 * With a handler hooked to the update-order-meta stand-in action, persistence
	 * is deferred to it; writing from both sides duplicated the meta row.
	 *
	 * @return void
	 */
	public function test_process_custom_checkout_data_defers_to_hooked_meta_handler() {
		$custom_checkout_fields = function ( $fields ) {
			$fields['order']['order_custom_field'] = [
				'type'     => 'text',
				'label'    => 'Order Custom Field',
				'required' => false,
			];
			return $fields;
		};
		add_filter( 'woocommerce_checkout_fields', $custom_checkout_fields );
		WC()->checkout()->checkout_fields = null;
		WC()->checkout()->get_checkout_fields();

		// Third-party pattern: persist through a separate order instance.
		$meta_handler = function ( $order_id, $custom_checkout_data ) {
			$order = wc_get_order( $order_id );
			foreach ( $custom_checkout_data as $key => $value ) {
				$order->update_meta_data( $key, $value );
			}
			$order->save();
		};
		add_action( 'wc_stripe_express_checkout_update_order_meta', $meta_handler, 10, 2 );

		$request = new \WP_REST_Request( 'POST', '/wc/stripe-ece/v1/test-request' );
		$request->set_param(
			'extensions',
			[
				'wc-stripe/express-checkout' => [
					'custom_checkout_data' => json_encode( [ 'order_custom_field' => 'gift wrap please' ] ),
				],
			]
		);

		$order                 = WC_Helper_Order::create_order();
		$custom_fields_support = $this->get_custom_fields_support();
		$custom_fields_support->process_custom_checkout_data( $order, $request );
		// The Store API saves the order after the hook.
		$order->save();

		$persisted = wc_get_order( $order->get_id() )->get_meta( 'order_custom_field', false );
		$this->assertCount( 1, $persisted );
		$this->assertSame( 'gift wrap please', $persisted[0]->value );

		remove_action( 'wc_stripe_express_checkout_update_order_meta', $meta_handler );
		remove_filter( 'woocommerce_checkout_fields', $custom_checkout_fields );
		WC()->checkout()->checkout_fields = null;
		WC()->checkout()->get_checkout_fields();
	}

	/**
	 * Client-supplied keys not registered as checkout fields must not be written
	 * to order meta or redirected to internal prop setters.
	 *
	 * @return void
	 */
	public function test_process_custom_checkout_data_ignores_unregistered_keys() {
		$custom_checkout_fields = function ( $fields ) {
			$fields['order']['order_custom_field'] = [
				'type'     => 'text',
				'label'    => 'Order Custom Field',
				'required' => false,
			];
			return $fields;
		};
		add_filter( 'woocommerce_checkout_fields', $custom_checkout_fields );
		WC()->checkout()->checkout_fields = null;
		WC()->checkout()->get_checkout_fields();

		$request = new \WP_REST_Request( 'POST', '/wc/stripe-ece/v1/test-request' );
		$request->set_param(
			'extensions',
			[
				'wc-stripe/express-checkout' => [
					'custom_checkout_data' => json_encode(
						[
							'order_custom_field' => 'legit value',
							'_billing_email'     => 'attacker@example.com',
							'_customer_user'     => '1',
							'_stripe_source_id'  => 'pm_attacker',
						]
					),
				],
			]
		);

		$order          = WC_Helper_Order::create_order();
		$original_email = $order->get_billing_email();

		$custom_fields_support = $this->get_custom_fields_support();
		$custom_fields_support->process_custom_checkout_data( $order, $request );

		$this->assertSame( 'legit value', $order->get_meta( 'order_custom_field' ) );
		$this->assertSame( '', $order->get_meta( '_customer_user' ) );
		$this->assertSame( '', $order->get_meta( '_stripe_source_id' ) );
		// WC_Data would redirect _billing_email to set_billing_email() if written.
		$this->assertSame( $original_email, $order->get_billing_email() );

		// Remove filters and reset checkout fields.
		remove_filter( 'woocommerce_checkout_fields', $custom_checkout_fields );
		WC()->checkout()->checkout_fields = null;
		WC()->checkout()->get_checkout_fields();
	}

	/**
	 * Classic-checkout custom field processing is enabled by default, and can be disabled via the opt-out filter.
	 *
	 * @return void
	 */
	public function test_classic_custom_fields_enabled_by_default() {
		$this->assertTrue( apply_filters( 'wc_stripe_express_checkout_enable_classic_checkout_custom_fields', true ) );

		$opt_out = '__return_false';
		add_filter( 'wc_stripe_express_checkout_enable_classic_checkout_custom_fields', $opt_out );
		$this->assertFalse( apply_filters( 'wc_stripe_express_checkout_enable_classic_checkout_custom_fields', true ) );
		remove_filter( 'wc_stripe_express_checkout_enable_classic_checkout_custom_fields', $opt_out );
	}

	/**
	 * Missing-field payloads and logging opt-out scenarios.
	 *
	 * @return array[]
	 */
	public function provide_missing_required_field_scenarios() {
		$both_fields_missing = [ 'billing_custom_field1', 'shipping_custom_field' ];
		$payload_scenarios   = [
			'payload present, shipping section in use' => [
				[
					'wc-stripe/express-checkout' => [
						'custom_checkout_data'      => '{}',
						'ship_to_different_address' => true,
					],
				],
				false,
				$both_fields_missing,
			],
			'payload present, shipping section unused' => [
				[
					'wc-stripe/express-checkout' => [
						'custom_checkout_data'      => '{"shipping_custom_field":""}',
						'ship_to_different_address' => false,
					],
				],
				false,
				[ 'billing_custom_field1' ],
			],
			'payload with an optional field value'     => [
				[
					'wc-stripe/express-checkout' => [
						'custom_checkout_data'      => '{"order_custom_field":"private-value"}',
						'ship_to_different_address' => true,
					],
				],
				false,
				$both_fields_missing,
			],
			'payload with one required field value'    => [
				[
					'wc-stripe/express-checkout' => [
						'custom_checkout_data'      => '{"billing_custom_field1":"private-value"}',
						'ship_to_different_address' => true,
					],
				],
				false,
				[ 'shipping_custom_field' ],
			],
			'payload absent (product/cart flow)'       => [
				[],
				true,
				[ 'billing_custom_field1' ],
			],
		];
		$scenarios           = [];
		foreach ( $payload_scenarios as $name => $args ) {
			$scenarios[ $name . ', default logging' ]     = array_merge( $args, [ null, true ] );
			$scenarios[ $name . ', logging disabled' ]    = array_merge( $args, [ '__return_false', false ] );
			$scenarios[ $name . ', falsy filter return' ] = array_merge( $args, [ '__return_null', false ] );
		}
		return $scenarios;
	}

	/**
	 * Missing required fields still throw when logging is disabled by a filter.
	 * Requests without a classic form payload are also flagged so the client can link to the checkout page.
	 * The cart needs a shipping address throughout, so the shipping field is only
	 * dropped when the payload says the shipping section was not in use.
	 *
	 * @dataProvider provide_missing_required_field_scenarios
	 * @param array $extensions Extensions param to set on the request.
	 * @param bool  $expects_link_to_checkout Whether the error should flag the client to link to the checkout page.
	 * @param array $expected_missing_field_keys Keys of the required fields left empty by the payload.
	 * @param string|null $logging_filter Callback overriding the logging decision, or null for the default.
	 * @param bool $expects_logging Whether an error should be logged.
	 * @return void
	 */
	public function test_process_custom_checkout_data_missing_data( $extensions, $expects_link_to_checkout, $expected_missing_field_keys, $logging_filter, $expects_logging ) {
		$custom_checkout_fields = function ( $fields ) {
			$fields['billing']['billing_custom_field1']  = [
				'type'     => 'text',
				'label'    => 'Billing Custom Field 1',
				'required' => true,
			];
			$fields['shipping']['shipping_custom_field'] = [
				'type'     => 'text',
				'label'    => 'Shipping Custom Field',
				'required' => true,
			];
			$fields['order']['order_custom_field']       = [
				'type'     => 'text',
				'label'    => 'Optional custom field',
				'required' => false,
			];
			return $fields;
		};
		add_filter( 'woocommerce_checkout_fields', $custom_checkout_fields );
		WC()->checkout()->checkout_fields = null;
		WC()->checkout()->get_checkout_fields();

		$request = new \WP_REST_Request( 'POST', '/wc/stripe-ece/v1/test-request' );
		$request->set_param( 'extensions', $extensions );

		$order                 = WC_Helper_Order::create_order();
		$custom_fields_support = $this->get_custom_fields_support();

		$original_logger   = WC_Stripe_Logger::$logger;
		$original_settings = WC_Stripe_Helper::get_stripe_settings();
		WC_Stripe_Helper::update_main_stripe_settings( array_merge( $original_settings, [ 'logging' => 'no' ] ) );

		if ( null !== $logging_filter ) {
			add_filter( 'wc_stripe_express_checkout_log_missing_required_fields', $logging_filter );
		}
		add_filter( 'woocommerce_cart_needs_shipping_address', '__return_true' );

		$logged_context = null;
		$logger         = $this->createMock( WC_Logger::class );
		$logger->expects( $expects_logging ? $this->once() : $this->never() )
			->method( 'error' )
			->with(
				$this->matchesRegularExpression( '/\A[a-f0-9-]+-\d{4,} Missing required custom fields in express checkout\.\z/' ),
				$this->callback(
					static function ( $context ) use ( &$logged_context ) {
						$logged_context = $context;
						return WC_Stripe_Logger::WC_LOG_FILENAME === $context['source'];
					}
				)
			);
		WC_Stripe_Logger::$logger = $logger;

		try {
			$custom_fields_support->process_custom_checkout_data( $order, $request );
			$this->fail( 'Expected RouteException for a missing required field.' );
		} catch ( RouteException $e ) {
			$message = $e->getMessage();
			$this->assertSame( 'wc_stripe_express_checkout_missing_required_fields', $e->getErrorCode() );
			$this->assertSame( 400, $e->getCode() );
			$this->assertSame( $expects_logging ? $message : null, $logged_context['error_message'] ?? null );
			$this->assertSame(
				$expects_logging ? $expected_missing_field_keys : null,
				$logged_context['missing_field_keys'] ?? null
			);
			$this->assertStringNotContainsString( 'private-value', wp_json_encode( $logged_context ) );

			// Fields the payload filled in must not be reported as missing.
			$required_field_labels = [
				'billing_custom_field1' => 'Billing Custom Field 1',
				'shipping_custom_field' => 'Shipping Custom Field',
			];
			foreach ( $required_field_labels as $key => $label ) {
				$field_error = $label . ' is a required field.';
				if ( in_array( $key, $expected_missing_field_keys, true ) ) {
					$this->assertStringContainsString( $field_error, $message );
				} else {
					$this->assertStringNotContainsString( $field_error, $message );
				}
			}
			$this->assertSame(
				$expects_link_to_checkout ? [ 'link_to_checkout' => true ] : [],
				$e->getAdditionalData()
			);
			$this->assertSame(
				$expects_logging ? $expects_link_to_checkout : null,
				$logged_context['link_to_checkout'] ?? null
			);
		} finally {
			if ( null !== $logging_filter ) {
				remove_filter( 'wc_stripe_express_checkout_log_missing_required_fields', $logging_filter );
			}
			remove_filter( 'woocommerce_cart_needs_shipping_address', '__return_true' );
			WC_Stripe_Logger::$logger = $original_logger;
			WC_Stripe_Helper::update_main_stripe_settings( $original_settings );
			remove_filter( 'woocommerce_checkout_fields', $custom_checkout_fields );
			WC()->checkout()->checkout_fields = null;
			WC()->checkout()->get_checkout_fields();
		}
	}

	/**
	 * Shipping-section states for a store with one required custom shipping field.
	 *
	 * @return array[]
	 */
	public function provide_shipping_fieldset_scenarios() {
		$payload = static function ( $custom_checkout_data, $ship_to_different_address = null ) {
			$data = [ 'custom_checkout_data' => wp_json_encode( $custom_checkout_data ) ];
			if ( null !== $ship_to_different_address ) {
				$data['ship_to_different_address'] = $ship_to_different_address;
			}
			return [ 'wc-stripe/express-checkout' => $data ];
		};

		return [
			// [ extensions, cart needs a shipping address, rejected, saved value or null when nothing is saved, ship to destination option ].
			'unticked, hidden input left blank'                 => [ $payload( [ 'shipping_custom_field' => '' ], false ), true, false, null ],
			'unticked, hidden input holds a value'              => [ $payload( [ 'shipping_custom_field' => 'stale' ], false ), true, false, null ],
			'no flag from a cached script'                      => [ $payload( [ 'shipping_custom_field' => '' ] ), true, false, null ],
			'flag is not a boolean'                             => [ $payload( [ 'shipping_custom_field' => '' ], '1' ), true, false, null ],
			'ticked, field left blank'                          => [ $payload( [ 'shipping_custom_field' => '' ], true ), true, true, null ],
			'ticked, field filled in'                           => [ $payload( [ 'shipping_custom_field' => 'Dock 4' ], true ), true, false, 'Dock 4' ],
			'cart needs no shipping address'                    => [ $payload( [], false ), false, false, null ],
			'ticked, cart needs no shipping address'            => [ $payload( [ 'shipping_custom_field' => '' ], true ), false, false, null ],
			'no classic form (product or cart page)'            => [ [], true, false, null ],
			// Stores where core renders the checkbox ticked, so the shipping fields show by default.
			'ticked by default, no classic form'                => [ [], true, true, null, 'shipping' ],
			'ticked by default, no flag from a cached script'   => [ $payload( [ 'shipping_custom_field' => '' ] ), true, true, null, 'shipping' ],
			'ticked by default, shopper unticked it'            => [ $payload( [ 'shipping_custom_field' => '' ], false ), true, false, null, 'shipping' ],
			'ticked by default, cart needs no shipping address' => [ [], false, false, null, 'shipping' ],
		];
	}

	/**
	 * Core only applies required shipping field checks when the shopper ticked "Ship to a
	 * different address" AND the cart needs a shipping address. We need to apply the same logic,
	 * falling back to core's default checkbox state when the request carries no flag.
	 *
	 * @dataProvider provide_shipping_fieldset_scenarios
	 * @param array       $extensions                  Extensions param to set on the request.
	 * @param bool        $cart_needs_shipping_address Whether the cart needs a shipping address.
	 * @param bool        $expects_rejection           Whether the order should be refused.
	 * @param string|null $expected_saved_value        Value saved on the order, or null when no meta is written.
	 * @param string      $ship_to_destination         Value of the `woocommerce_ship_to_destination` option.
	 * @return void
	 */
	public function test_process_custom_checkout_data_follows_core_shipping_fieldset_rules( $extensions, $cart_needs_shipping_address, $expects_rejection, $expected_saved_value, $ship_to_destination = 'billing' ) {
		$custom_checkout_fields = function ( $fields ) {
			$fields['shipping']['shipping_custom_field'] = [
				'type'     => 'text',
				'label'    => 'Shipping Custom Field',
				'required' => true,
			];
			return $fields;
		};
		add_filter( 'woocommerce_checkout_fields', $custom_checkout_fields );
		WC()->checkout()->checkout_fields = null;
		WC()->checkout()->get_checkout_fields();

		$needs_shipping_address = $cart_needs_shipping_address ? '__return_true' : '__return_false';
		add_filter( 'woocommerce_cart_needs_shipping_address', $needs_shipping_address );

		$original_ship_to_destination = get_option( 'woocommerce_ship_to_destination' );
		update_option( 'woocommerce_ship_to_destination', $ship_to_destination );

		$request = new \WP_REST_Request( 'POST', '/wc/stripe-ece/v1/test-request' );
		$request->set_param( 'extensions', $extensions );

		$order = WC_Helper_Order::create_order();

		$rejection = null;
		try {
			$this->get_custom_fields_support()->process_custom_checkout_data( $order, $request );
		} catch ( RouteException $e ) {
			$rejection = $e;
		} finally {
			update_option( 'woocommerce_ship_to_destination', $original_ship_to_destination );
			remove_filter( 'woocommerce_cart_needs_shipping_address', $needs_shipping_address );
			remove_filter( 'woocommerce_checkout_fields', $custom_checkout_fields );
			WC()->checkout()->checkout_fields = null;
			WC()->checkout()->get_checkout_fields();
		}

		if ( $expects_rejection ) {
			$this->assertNotNull( $rejection, 'Expected the blank required shipping field to refuse the order.' );
			$this->assertSame( 'wc_stripe_express_checkout_missing_required_fields', $rejection->getErrorCode() );
			$this->assertSame( 'Shipping Custom Field is a required field.', $rejection->getMessage() );
			// Without the classic form, the shopper must be sent to checkout to fill the field in.
			$this->assertSame( empty( $extensions ) ? [ 'link_to_checkout' => true ] : [], $rejection->getAdditionalData() );
		} else {
			$this->assertNull( $rejection, 'Unexpected rejection: ' . ( $rejection ? $rejection->getMessage() : '' ) );
		}

		$this->assertSame( null !== $expected_saved_value, $order->meta_exists( 'shipping_custom_field' ) );
		$this->assertSame( (string) $expected_saved_value, $order->get_meta( 'shipping_custom_field' ) );
	}

	/**
	 * Merchant-supplied labels reach the Blocks notice unescaped, so markup in a label
	 * must not survive into the error message.
	 *
	 * @return void
	 */
	public function test_process_custom_checkout_data_strips_markup_from_field_labels() {
		$custom_checkout_fields = function ( $fields ) {
			$fields['billing']['billing_custom_field1'] = [
				'type'     => 'text',
				'label'    => 'Size <XL> <a href="https://example.com/gift">free gift</a>',
				'required' => true,
			];
			return $fields;
		};
		add_filter( 'woocommerce_checkout_fields', $custom_checkout_fields );
		WC()->checkout()->checkout_fields = null;
		WC()->checkout()->get_checkout_fields();

		$request = new \WP_REST_Request( 'POST', '/wc/stripe-ece/v1/test-request' );
		$request->set_param( 'extensions', [] );

		$order                 = WC_Helper_Order::create_order();
		$custom_fields_support = $this->get_custom_fields_support();

		try {
			$custom_fields_support->process_custom_checkout_data( $order, $request );
			$this->fail( 'Expected RouteException for a missing required field.' );
		} catch ( RouteException $e ) {
			$this->assertSame( 'Size  free gift is a required field.', $e->getMessage() );
			$this->assertStringNotContainsString( '<', $e->getMessage() );
		} finally {
			remove_filter( 'woocommerce_checkout_fields', $custom_checkout_fields );
			WC()->checkout()->checkout_fields = null;
			WC()->checkout()->get_checkout_fields();
		}
	}

	/**
	 * On a store whose checkout page uses the checkout block, a request without
	 * the classic-form payload must not be refused for required classic fields:
	 * no page in the buyer's flow renders them, so the refusal would be permanent.
	 * The third-party stand-in actions must still fire for such requests, and the
	 * bypassed required fields must leave a debug-level trace for support, since
	 * the order completes without values the merchant marked required.
	 *
	 * @return void
	 */
	public function test_process_custom_checkout_data_skips_required_field_enforcement_on_block_checkout_store() {
		$custom_checkout_fields = function ( $fields ) {
			$fields['billing']['billing_custom_field1'] = [
				'type'     => 'text',
				'label'    => 'Billing Custom Field 1',
				'required' => true,
			];
			return $fields;
		};
		add_filter( 'woocommerce_checkout_fields', $custom_checkout_fields );
		WC()->checkout()->checkout_fields = null;
		WC()->checkout()->get_checkout_fields();

		$original_checkout_page_id = get_option( 'woocommerce_checkout_page_id' );
		$block_checkout_page_id    = $this->factory->post->create(
			[
				'post_type'    => 'page',
				'post_content' => '<!-- wp:woocommerce/checkout /-->',
			]
		);
		update_option( 'woocommerce_checkout_page_id', $block_checkout_page_id );

		// Requests from a block checkout page carry no custom-data payload,
		// since the client can only collect values from a classic form.
		$request = new \WP_REST_Request( 'POST', '/wc/stripe-ece/v1/test-request' );
		$request->set_param( 'extensions', [] );

		$update_order_meta_calls = 0;
		$meta_handler            = function () use ( &$update_order_meta_calls ) {
			++$update_order_meta_calls;
		};
		add_action( 'wc_stripe_express_checkout_update_order_meta', $meta_handler );

		$order                 = WC_Helper_Order::create_order();
		$custom_fields_support = $this->get_custom_fields_support();

		$original_logger   = WC_Stripe_Logger::$logger;
		$original_settings = WC_Stripe_Helper::get_stripe_settings();
		WC_Stripe_Helper::update_main_stripe_settings( array_merge( $original_settings, [ 'logging' => 'yes' ] ) );

		$logger = $this->createMock( WC_Logger::class );
		$logger->expects( $this->once() )
			->method( 'debug' )
			->with(
				$this->matchesRegularExpression( '/\A[a-f0-9-]+-\d{4,} Skipped enforcing required classic custom fields for an express checkout order; the block checkout cannot render them\.\z/' ),
				$this->callback(
					static function ( $context ) {
						return [ 'billing_custom_field1' ] === $context['missing_field_keys'];
					}
				)
			);
		WC_Stripe_Logger::$logger = $logger;

		try {
			$custom_fields_support->process_custom_checkout_data( $order, $request );
			$this->assertSame( 1, $update_order_meta_calls );
		} catch ( Exception $e ) {
			$this->fail( 'Block-checkout stores must not be blocked on classic required fields, but got: ' . $e->getMessage() );
		} finally {
			WC_Stripe_Logger::$logger = $original_logger;
			WC_Stripe_Helper::update_main_stripe_settings( $original_settings );
			remove_action( 'wc_stripe_express_checkout_update_order_meta', $meta_handler );
			update_option( 'woocommerce_checkout_page_id', $original_checkout_page_id );
			wp_delete_post( $block_checkout_page_id, true );
			remove_filter( 'woocommerce_checkout_fields', $custom_checkout_fields );
			WC()->checkout()->checkout_fields = null;
			WC()->checkout()->get_checkout_fields();
		}
	}

	/**
	 * A site can serve a classic (shortcode) checkout alongside a block checkout
	 * page. When the request carries the classic-form payload, the buyer was on
	 * a page with the classic form, so required fields stay enforced even though
	 * the configured checkout page is block-based — without the link-to-checkout
	 * flag, which only applies when the payload is absent.
	 *
	 * @return void
	 */
	public function test_process_custom_checkout_data_enforces_required_fields_on_block_checkout_store_with_classic_payload() {
		$custom_checkout_fields = function ( $fields ) {
			$fields['billing']['billing_custom_field1'] = [
				'type'     => 'text',
				'label'    => 'Billing Custom Field 1',
				'required' => true,
			];
			return $fields;
		};
		add_filter( 'woocommerce_checkout_fields', $custom_checkout_fields );
		WC()->checkout()->checkout_fields = null;
		WC()->checkout()->get_checkout_fields();

		$original_checkout_page_id = get_option( 'woocommerce_checkout_page_id' );
		$block_checkout_page_id    = $this->factory->post->create(
			[
				'post_type'    => 'page',
				'post_content' => '<!-- wp:woocommerce/checkout /-->',
			]
		);
		update_option( 'woocommerce_checkout_page_id', $block_checkout_page_id );

		$request = new \WP_REST_Request( 'POST', '/wc/stripe-ece/v1/test-request' );
		$request->set_param(
			'extensions',
			[
				'wc-stripe/express-checkout' => [
					'custom_checkout_data' => '{}',
				],
			]
		);

		$order                 = WC_Helper_Order::create_order();
		$custom_fields_support = $this->get_custom_fields_support();

		try {
			$custom_fields_support->process_custom_checkout_data( $order, $request );
			$this->fail( 'Expected RouteException for a missing required field.' );
		} catch ( RouteException $e ) {
			$this->assertSame( 'wc_stripe_express_checkout_missing_required_fields', $e->getErrorCode() );
			$this->assertStringContainsString( 'Billing Custom Field 1 is a required field.', $e->getMessage() );
			$this->assertArrayNotHasKey( 'link_to_checkout', $e->getAdditionalData() );
		} finally {
			update_option( 'woocommerce_checkout_page_id', $original_checkout_page_id );
			wp_delete_post( $block_checkout_page_id, true );
			remove_filter( 'woocommerce_checkout_fields', $custom_checkout_fields );
			WC()->checkout()->checkout_fields = null;
			WC()->checkout()->get_checkout_fields();
		}
	}

	/**
	 * Non-express-checkout Store API requests are skipped entirely, so a missing required custom field does not block them.
	 *
	 * @return void
	 */
	public function test_process_custom_checkout_data_skips_non_express_checkout_request() {
		$custom_checkout_fields = function ( $fields ) {
			$fields['billing']['billing_custom_field1'] = [
				'type'     => 'text',
				'label'    => 'Billing Custom Field 1',
				'required' => true,
			];
			return $fields;
		};
		add_filter( 'woocommerce_checkout_fields', $custom_checkout_fields );
		WC()->checkout()->checkout_fields = null;
		WC()->checkout()->get_checkout_fields();

		// A normal checkout request carries no express checkout custom field data.
		$request = new \WP_REST_Request( 'POST', '/wc/stripe-ece/v1/test-request' );
		$request->set_param( 'extensions', [] );

		$order                 = WC_Helper_Order::create_order();
		$custom_fields_support = $this->get_custom_fields_support( false );

		// Required field missing, but a non-express request must not be blocked.
		try {
			$custom_fields_support->process_custom_checkout_data( $order, $request );
			$this->assertTrue( true );
		} catch ( Exception $e ) {
			$this->fail( 'Non-express-checkout requests must be skipped, but got: ' . $e->getMessage() );
		}

		// Remove filters and reset checkout fields.
		remove_filter( 'woocommerce_checkout_fields', $custom_checkout_fields );
		WC()->checkout()->checkout_fields = null;
		WC()->checkout()->get_checkout_fields();
	}

	/**
	 * Core account fields are not custom fields; merchant fields still are.
	 *
	 * @return void
	 */
	public function test_get_custom_checkout_fields_classic_excludes_core_account_fields() {
		update_option( 'woocommerce_registration_generate_username', 'no' );
		update_option( 'woocommerce_registration_generate_password', 'no' );

		$custom_checkout_fields = function ( $fields ) {
			$fields['billing']['billing_custom_field1'] = [
				'type'     => 'text',
				'label'    => 'Billing Custom Field 1',
				'required' => true,
			];
			return $fields;
		};
		add_filter( 'woocommerce_checkout_fields', $custom_checkout_fields );
		WC()->checkout()->checkout_fields = null;
		WC()->checkout()->get_checkout_fields();

		try {
			$fields = $this->get_custom_fields_support()->get_custom_checkout_fields( 'classic' );

			$this->assertArrayNotHasKey( 'account_username', $fields );
			$this->assertArrayNotHasKey( 'account_password', $fields );
			$this->assertArrayHasKey( 'billing_custom_field1', $fields );
		} finally {
			remove_filter( 'woocommerce_checkout_fields', $custom_checkout_fields );
			update_option( 'woocommerce_registration_generate_username', 'yes' );
			update_option( 'woocommerce_registration_generate_password', 'yes' );
			WC()->checkout()->checkout_fields = null;
			WC()->checkout()->get_checkout_fields();
		}
	}

	/**
	 * Regression: express payments must not require account_password when
	 * auto-generated passwords are disabled.
	 *
	 * @return void
	 */
	public function test_process_custom_checkout_data_allows_express_payment_when_password_generation_disabled() {
		update_option( 'woocommerce_registration_generate_password', 'no' );
		WC()->checkout()->checkout_fields = null;
		WC()->checkout()->get_checkout_fields();

		$request = new \WP_REST_Request( 'POST', '/wc/stripe-ece/v1/test-request' );
		$request->set_param( 'extensions', [] );

		$order                 = WC_Helper_Order::create_order();
		$custom_fields_support = $this->get_custom_fields_support();

		try {
			$custom_fields_support->process_custom_checkout_data( $order, $request );
			$this->assertTrue( true );
		} catch ( Exception $e ) {
			$this->fail( 'Express payment must not require account_password, but got: ' . $e->getMessage() );
		} finally {
			update_option( 'woocommerce_registration_generate_password', 'yes' );
			WC()->checkout()->checkout_fields = null;
			WC()->checkout()->get_checkout_fields();
		}
	}
}
