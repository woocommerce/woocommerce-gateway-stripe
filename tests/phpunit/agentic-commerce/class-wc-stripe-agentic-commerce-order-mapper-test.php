<?php
/**
 * Tests for WC_Stripe_Agentic_Commerce_Order_Mapper
 *
 * @package WooCommerce\Stripe\Tests
 */

use Automattic\WooCommerce\Enums\OrderStatus;

/**
 * Class WC_Stripe_Agentic_Commerce_Order_Mapper_Test
 *
 * Tests the order mapper for Agentic Commerce.
 */
class WC_Stripe_Agentic_Commerce_Order_Mapper_Test extends WP_UnitTestCase {

	/**
	 * The mapper instance under test.
	 *
	 * @var WC_Stripe_Agentic_Commerce_Order_Mapper
	 */
	private $mapper;

	/**
	 * A default product used by build_checkout_session when no line_items override is provided.
	 *
	 * @var \WC_Product
	 */
	private $default_product;

	/**
	 * Filter callback that allowlists the agentic `created_via` value for `payment_complete()`.
	 *
	 * @var callable|null
	 */
	private $payment_complete_filter;

	/**
	 * Setup test environment before each test.
	 *
	 * @return void
	 */
	public function setUp(): void {
		parent::setUp();

		$this->mapper          = new WC_Stripe_Agentic_Commerce_Order_Mapper();
		$this->default_product = WC_Helper_Product::create_simple_product(
			true,
			[
				'regular_price' => '10.00',
				'price'         => '10.00',
				'sku'           => 'MAPPER-DEFAULT-' . uniqid(),
			]
		);

		// WC 10.8+ blocks payment_complete() unless `created_via` is allowlisted.
		// In production the integration's register_hooks() wires this up; mirror it here.
		$this->payment_complete_filter = function ( $allowed ) {
			if ( ! is_array( $allowed ) ) {
				$allowed = [];
			}
			$allowed[] = WC_Stripe_Agentic_Commerce_Order_Mapper::CREATED_VIA;
			return $allowed;
		};
		add_filter( 'woocommerce_payment_complete_allowed_created_via_values', $this->payment_complete_filter );
	}

	/**
	 * Cleanup after each test.
	 *
	 * @return void
	 */
	public function tearDown(): void {
		if ( $this->payment_complete_filter ) {
			remove_filter( 'woocommerce_payment_complete_allowed_created_via_values', $this->payment_complete_filter );
			$this->payment_complete_filter = null;
		}
		if ( $this->default_product ) {
			$this->default_product->delete( true );
		}
		parent::tearDown();
	}

	/**
	 * Test creating an order from a complete checkout session.
	 *
	 * @return void
	 */
	public function test_create_order_from_complete_checkout_session() {
		$product = WC_Helper_Product::create_simple_product(
			true,
			[
				'regular_price' => '25.00',
				'price'         => '25.00',
				'sku'           => 'MAPPER-COMPLETE-' . uniqid(),
			]
		);
		$session = $this->build_checkout_session(
			[
				'amount_total'    => 2500,
				'amount_subtotal' => 2500,
				'line_items'      => $this->build_line_items(
					[
						[
							'lookup_key'      => (string) $product->get_sku(),
							'description'     => 'Test Product',
							'quantity'        => 1,
							'unit_amount'     => 2500,
							'amount_total'    => 2500,
							'amount_subtotal' => 2500,
							'amount_tax'      => 0,
						],
					]
				),
				'total_details'   => (object) [
					'amount_shipping' => 0,
					'amount_tax'      => 0,
					'amount_discount' => 0,
				],
			]
		);

		$order = $this->mapper->create_order_from_checkout_session( $session );

		$this->assertInstanceOf( 'WC_Order', $order );
		$this->assertGreaterThan( 0, $order->get_id() );
		$this->assertEquals( '25.00', $order->get_total() );
		$this->assertEquals( 'processing', $order->get_status() );
		$this->assertEquals( WC_Stripe_Agentic_Commerce_Order_Mapper::CREATED_VIA, $order->get_created_via() );

		$order->delete( true );
		$product->delete( true );
	}

	/**
	 * Integration guard for the legacy product-ID fallback: a SKU-less product
	 * synced under the old "external_reference = product_id" contract still
	 * resolves end-to-end through `map_line_items() → resolve_product()` and
	 * an order is created. Catches regressions in how the fallback is plumbed
	 * across the resolver helper and the mapper.
	 *
	 * @return void
	 */
	public function test_create_order_resolves_line_item_via_legacy_product_id_fallback() {
		$product = WC_Helper_Product::create_simple_product(
			true,
			[
				'regular_price' => '25.00',
				'price'         => '25.00',
				'sku'           => '',
			]
		);
		$session = $this->build_checkout_session(
			[
				'amount_total'    => 2500,
				'amount_subtotal' => 2500,
				'line_items'      => $this->build_line_items(
					[
						[
							'lookup_key'      => (string) $product->get_id(),
							'description'     => 'Test Product',
							'quantity'        => 1,
							'unit_amount'     => 2500,
							'amount_total'    => 2500,
							'amount_subtotal' => 2500,
							'amount_tax'      => 0,
						],
					]
				),
				'total_details'   => (object) [
					'amount_shipping' => 0,
					'amount_tax'      => 0,
					'amount_discount' => 0,
				],
			]
		);

		try {
			$order = $this->mapper->create_order_from_checkout_session( $session );

			$this->assertInstanceOf( 'WC_Order', $order );
			$this->assertGreaterThan( 0, $order->get_id() );
			$this->assertEquals( '25.00', $order->get_total() );

			$items = array_values( $order->get_items() );
			$this->assertCount( 1, $items );
			$this->assertSame( $product->get_id(), $items[0]->get_product_id() );

			$order->delete( true );
		} finally {
			$product->delete( true );
		}
	}

	/**
	 * Test that the order currency is set from the checkout session.
	 *
	 * @return void
	 */
	public function test_order_currency_is_set_from_session() {
		$session = $this->build_checkout_session( [ 'currency' => 'eur' ] );
		$order   = $this->mapper->create_order_from_checkout_session( $session );

		$this->assertEquals( 'EUR', $order->get_currency() );

		$order->delete( true );
	}

	/**
	 * Test that an unsupported currency throws an exception.
	 *
	 * @return void
	 */
	public function test_exception_thrown_for_unsupported_currency() {
		$session = $this->build_checkout_session( [ 'currency' => 'zzz' ] );

		$this->expectException( Exception::class );
		$this->expectExceptionMessage( 'unsupported currency' );

		$this->mapper->create_order_from_checkout_session( $session );
	}

	/**
	 * Test that an invalid email throws an exception.
	 *
	 * @return void
	 */
	public function test_exception_thrown_for_invalid_email() {
		$session = $this->build_checkout_session(
			[
				'customer_email'   => 'not-an-email',
				'customer_details' => (object) [
					'email' => 'not-an-email',
					'name'  => 'Test User',
					'phone' => null,
				],
			]
		);

		$this->expectException( Exception::class );
		$this->expectExceptionMessage( 'has no customer email' );

		$this->mapper->create_order_from_checkout_session( $session );
	}

	/**
	 * Test that a missing email throws an exception.
	 *
	 * @return void
	 */
	public function test_exception_thrown_when_email_is_absent() {
		$session = $this->build_checkout_session(
			[
				'customer_email'   => null,
				'customer_details' => (object) [
					'email' => null,
					'name'  => 'No Email User',
					'phone' => null,
				],
			]
		);

		$this->expectException( Exception::class );
		$this->expectExceptionMessage( 'has no customer email' );

		$this->mapper->create_order_from_checkout_session( $session );
	}

	/**
	 * Test that the payment method is set to Stripe.
	 *
	 * @return void
	 */
	public function test_payment_method_is_set_to_stripe() {
		$session = $this->build_checkout_session();
		$order   = $this->mapper->create_order_from_checkout_session( $session );

		$this->assertEquals( 'stripe', $order->get_payment_method() );

		$order->delete( true );
	}

	/**
	 * Test that Stripe metadata is stored on the order.
	 *
	 * @return void
	 */
	public function test_stripe_metadata_is_stored() {
		$session = $this->build_checkout_session(
			[
				'payment_intent' => (object) [ 'id' => 'pi_test_metadata' ],
				'customer'       => 'cus_test_metadata',
			]
		);
		$order   = $this->mapper->create_order_from_checkout_session( $session );

		$this->assertEquals( 'pi_test_metadata', $order->get_meta( '_stripe_intent_id', true ) );
		$this->assertEquals( 'cus_test_metadata', $order->get_meta( '_stripe_customer_id', true ) );
		$this->assertEquals( 'usd', $order->get_meta( '_stripe_currency', true ) );
		$this->assertEquals( 'cs_test_123', $order->get_meta( '_stripe_checkout_session_id', true ) );

		$order->delete( true );
	}

	/**
	 * Tests that Order Attribution meta is written from the session's agent
	 * details so the admin Origin column shows the originating agent.
	 *
	 * @return void
	 */
	public function test_order_attribution_meta_is_stored_for_agentic_session() {
		$session = $this->build_checkout_session(
			[
				'payment_intent' => (object) [
					'id'            => 'pi_test_attribution',
					'agent_details' => (object) [
						'network_business_profile' => 'ChatGPT',
					],
				],
			]
		);
		$order   = $this->mapper->create_order_from_checkout_session( $session );

		$this->assertEquals( 'referral', $order->get_meta( '_wc_order_attribution_source_type', true ) );
		$this->assertEquals( 'ChatGPT', $order->get_meta( '_wc_order_attribution_utm_source', true ) );

		$order->delete( true );
	}

	/**
	 * Tests that the agent source is sanitized before it is stored: the value
	 * comes from an external payload and is later rendered in the admin Origin
	 * column, so tags and control characters must not reach the database.
	 *
	 * @return void
	 */
	public function test_order_attribution_agent_source_is_sanitized() {
		$session = $this->build_checkout_session(
			[
				'payment_intent' => (object) [
					'id'            => 'pi_test_attr_sanitize',
					'agent_details' => (object) [
						'network_business_profile' => "  <script>alert(1)</script>Agent\tName\n",
					],
				],
			]
		);
		$order   = $this->mapper->create_order_from_checkout_session( $session );

		// sanitize_text_field() drops script tags with their contents, strips
		// the surrounding whitespace, and collapses the tab and newline.
		$this->assertSame( 'Agent Name', $order->get_meta( '_wc_order_attribution_utm_source', true ) );

		$order->delete( true );
	}

	/**
	 * Tests that no Order Attribution meta is written when the agent source
	 * sanitizes to an empty string, so a dangling "Referral:" with no source
	 * never reaches the Origin column.
	 *
	 * @return void
	 */
	public function test_order_attribution_meta_is_not_stored_when_agent_source_sanitizes_to_empty() {
		$session = $this->build_checkout_session(
			[
				'payment_intent' => (object) [
					'id'            => 'pi_test_attr_empty',
					'agent_details' => (object) [
						'network_business_profile' => '<script>alert(1)</script>',
					],
				],
			]
		);
		$order   = $this->mapper->create_order_from_checkout_session( $session );

		// A dangling source type without a source must not be written either.
		$this->assertSame( '', $order->get_meta( '_wc_order_attribution_source_type', true ) );
		$this->assertSame( '', $order->get_meta( '_wc_order_attribution_utm_source', true ) );

		$order->delete( true );
	}

	/**
	 * Tests that no Order Attribution meta is written when the session carries
	 * no agent details, leaving the Origin column untouched.
	 *
	 * @return void
	 */
	public function test_order_attribution_meta_is_not_stored_without_agent_details() {
		$session = $this->build_checkout_session();
		$order   = $this->mapper->create_order_from_checkout_session( $session );

		$this->assertSame( '', $order->get_meta( '_wc_order_attribution_source_type', true ) );
		$this->assertSame( '', $order->get_meta( '_wc_order_attribution_utm_source', true ) );

		$order->delete( true );
	}

	/**
	 * Test that the order status is set to processing.
	 *
	 * @return void
	 */
	public function test_order_status_is_processing() {
		$session = $this->build_checkout_session();
		$order   = $this->mapper->create_order_from_checkout_session( $session );

		$this->assertEquals( 'processing', $order->get_status() );

		$order->delete( true );
	}

	/**
	 * Test that an existing customer is linked by email.
	 *
	 * @return void
	 */
	public function test_existing_customer_linked_by_email() {
		$user_id = $this->factory->user->create( [ 'user_email' => 'existing@example.com' ] );
		$session = $this->build_checkout_session(
			[
				'customer_email'   => 'existing@example.com',
				'customer_details' => (object) [
					'email'   => 'existing@example.com',
					'name'    => 'Existing User',
					'phone'   => null,
					'address' => (object) [
						'line1'       => '123 Main St',
						'city'        => 'Anytown',
						'state'       => 'CA',
						'postal_code' => '90210',
						'country'     => 'US',
					],
				],
			]
		);

		$order       = $this->mapper->create_order_from_checkout_session( $session );
		$customer_id = $order->get_customer_id();

		$order->delete( true );
		wp_delete_user( $user_id );

		$this->assertEquals( $user_id, $customer_id );
	}

	/**
	 * Test that a guest order is created when no matching user exists.
	 *
	 * @return void
	 */
	public function test_guest_order_created_when_no_matching_user() {
		$session = $this->build_checkout_session(
			[
				'customer_email'   => 'nonexistent@example.com',
				'customer_details' => (object) [
					'email'   => 'nonexistent@example.com',
					'name'    => 'Guest User',
					'phone'   => null,
					'address' => (object) [
						'line1'       => '123 Main St',
						'city'        => 'Anytown',
						'state'       => 'CA',
						'postal_code' => '90210',
						'country'     => 'US',
					],
				],
			]
		);

		$order = $this->mapper->create_order_from_checkout_session( $session );

		$this->assertEquals( 0, $order->get_customer_id() );
		$this->assertEquals( 'nonexistent@example.com', $order->get_billing_email() );

		$order->delete( true );
	}

	/**
	 * Test that line items are mapped with a known product.
	 *
	 * @return void
	 */
	public function test_line_items_mapped_with_known_product() {
		$product = WC_Helper_Product::create_simple_product(
			true,
			[
				'regular_price' => '15.00',
				'price'         => '15.00',
				'sku'           => 'MAPPER-KNOWN-' . uniqid(),
			]
		);
		$session = $this->build_checkout_session(
			[
				'amount_total'    => 1500,
				'amount_subtotal' => 1500,
				'line_items'      => $this->build_line_items(
					[
						[
							'lookup_key'      => (string) $product->get_sku(),
							'description'     => 'Test Product',
							'quantity'        => 1,
							'unit_amount'     => 1500,
							'amount_total'    => 1500,
							'amount_subtotal' => 1500,
							'amount_tax'      => 0,
						],
					]
				),
				'total_details'   => (object) [
					'amount_shipping' => 0,
					'amount_tax'      => 0,
					'amount_discount' => 0,
				],
			]
		);

		$expected_product_id = $product->get_id();
		$order               = $this->mapper->create_order_from_checkout_session( $session );
		$items               = $order->get_items();
		$item                = reset( $items );
		$product_id          = $item instanceof WC_Order_Item_Product ? $item->get_product_id() : null;
		$quantity            = $item instanceof WC_Order_Item_Product ? $item->get_quantity() : null;
		$total               = $item instanceof WC_Order_Item_Product ? wc_format_decimal( $item->get_total(), 2 ) : null;

		$order->delete( true );
		$product->delete( true );

		$this->assertCount( 1, $items );
		$this->assertInstanceOf( WC_Order_Item_Product::class, $item );
		$this->assertEquals( $expected_product_id, $product_id );
		$this->assertEquals( 1, $quantity );
		$this->assertEquals( '15.00', $total );
	}

	/**
	 * Test that an exception is thrown when the external_reference SKU does not resolve to a product.
	 *
	 * @return void
	 */
	public function test_exception_thrown_when_sku_does_not_resolve_to_product() {
		$session = $this->build_checkout_session(
			[
				'amount_total'    => 999,
				'amount_subtotal' => 999,
				'line_items'      => $this->build_line_items(
					[
						[
							'lookup_key'      => 'SKU-DOES-NOT-EXIST-' . uniqid(),
							'description'     => 'Unknown Widget',
							'quantity'        => 1,
							'unit_amount'     => 999,
							'amount_total'    => 999,
							'amount_subtotal' => 999,
							'amount_tax'      => 0,
						],
					]
				),
				'total_details'   => (object) [
					'amount_shipping' => 0,
					'amount_tax'      => 0,
					'amount_discount' => 0,
				],
			]
		);

		$this->expectException( Exception::class );
		$this->expectExceptionMessage( 'has no external_reference that resolves to a WooCommerce product' );

		$this->mapper->create_order_from_checkout_session( $session );
	}

	/**
	 * Test that an exception is thrown when a line item has no external_reference.
	 *
	 * @return void
	 */
	public function test_exception_thrown_when_line_item_has_no_external_reference() {
		$session = $this->build_checkout_session(
			[
				'amount_total'    => 999,
				'amount_subtotal' => 999,
				'line_items'      => $this->build_line_items(
					[
						[
							'lookup_key'      => null,
							'description'     => 'Ad-hoc Item',
							'quantity'        => 1,
							'unit_amount'     => 999,
							'amount_total'    => 999,
							'amount_subtotal' => 999,
							'amount_tax'      => 0,
						],
					]
				),
				'total_details'   => (object) [
					'amount_shipping' => 0,
					'amount_tax'      => 0,
					'amount_discount' => 0,
				],
			]
		);

		$this->expectException( Exception::class );
		$this->expectExceptionMessage( 'has no external_reference that resolves to a WooCommerce product' );

		$this->mapper->create_order_from_checkout_session( $session );
	}

	/**
	 * Test that line item quantity is preserved.
	 *
	 * @return void
	 */
	public function test_line_item_quantity_is_preserved() {
		$product = WC_Helper_Product::create_simple_product(
			true,
			[
				'regular_price' => '10.00',
				'price'         => '10.00',
				'sku'           => 'MAPPER-QTY-' . uniqid(),
			]
		);
		$session = $this->build_checkout_session(
			[
				'amount_total'    => 3000,
				'amount_subtotal' => 3000,
				'line_items'      => $this->build_line_items(
					[
						[
							'lookup_key'      => (string) $product->get_sku(),
							'description'     => 'Test Product',
							'quantity'        => 3,
							'unit_amount'     => 1000,
							'amount_total'    => 3000,
							'amount_subtotal' => 3000,
							'amount_tax'      => 0,
						],
					]
				),
				'total_details'   => (object) [
					'amount_shipping' => 0,
					'amount_tax'      => 0,
					'amount_discount' => 0,
				],
			]
		);

		$order = $this->mapper->create_order_from_checkout_session( $session );
		$items = $order->get_items();
		$item  = reset( $items );

		$this->assertEquals( 3, $item->get_quantity() );
		$this->assertEquals( '30.00', wc_format_decimal( $item->get_total(), 2 ) );

		$order->delete( true );
		$product->delete( true );
	}

	/**
	 * Test currency conversion from Stripe amounts.
	 *
	 * Each case creates a product whose WC price matches the expected converted
	 * Stripe amount, then verifies the order total after the mapper runs.
	 *
	 * @dataProvider data_provider_currency_conversion
	 *
	 * @param float  $product_price   The WC product price.
	 * @param int    $stripe_amount   The Stripe amount in smallest currency unit.
	 * @param string $currency        The currency code.
	 * @param float  $expected_amount The expected WC order total.
	 * @return void
	 */
	public function test_currency_conversion( float $product_price, int $stripe_amount, string $currency, float $expected_amount ) {
		$product = WC_Helper_Product::create_simple_product(
			true,
			[
				'regular_price' => (string) $product_price,
				'price'         => (string) $product_price,
				'sku'           => 'MAPPER-CURRENCY-' . uniqid(),
			]
		);

		$session = $this->build_checkout_session(
			[
				'currency'        => $currency,
				'amount_total'    => $stripe_amount,
				'amount_subtotal' => $stripe_amount,
				'line_items'      => $this->build_line_items(
					[
						[
							'lookup_key'      => (string) $product->get_sku(),
							'description'     => 'Test',
							'quantity'        => 1,
							'unit_amount'     => $stripe_amount,
							'amount_total'    => $stripe_amount,
							'amount_subtotal' => $stripe_amount,
							'amount_tax'      => 0,
						],
					]
				),
				'total_details'   => (object) [
					'amount_shipping' => 0,
					'amount_tax'      => 0,
					'amount_discount' => 0,
				],
			]
		);

		$order = $this->mapper->create_order_from_checkout_session( $session );

		$this->assertEquals(
			$expected_amount,
			(float) $order->get_total(),
			"Failed converting $stripe_amount $currency to $expected_amount"
		);

		$order->delete( true );
		$product->delete( true );
	}

	/**
	 * Data provider for currency conversion tests.
	 *
	 * @return array<string, array{float, int, string, float}>
	 */
	public function data_provider_currency_conversion(): array {
		return [
			'USD standard'      => [ 10.00, 1000, 'usd', 10.00 ],
			'EUR cents'         => [ 0.99, 99, 'eur', 0.99 ],
			'JPY no-decimal'    => [ 1000.00, 1000, 'jpy', 1000.00 ],
			'BHD three-decimal' => [ 1.00, 1000, 'bhd', 1.00 ],
		];
	}

	/**
	 * Test splitting full names into first and last.
	 *
	 * We test name splitting through the address mapping by checking the
	 * billing first and last name on the created order.
	 *
	 * @dataProvider data_provider_name_splitting
	 *
	 * @param string $full_name      The full name from Stripe.
	 * @param string $expected_first Expected first name.
	 * @param string $expected_last  Expected last name.
	 * @return void
	 */
	public function test_name_splitting( string $full_name, string $expected_first, string $expected_last ) {
		$session = $this->build_checkout_session(
			[
				'customer_details' => (object) [
					'email'   => 'test@example.com',
					'name'    => $full_name,
					'phone'   => null,
					'address' => (object) [
						'line1'       => '123 Main St',
						'city'        => 'Anytown',
						'state'       => 'CA',
						'postal_code' => '90210',
						'country'     => 'US',
					],
				],
			]
		);

		$order = $this->mapper->create_order_from_checkout_session( $session );

		$this->assertEquals( $expected_first, $order->get_billing_first_name() );
		$this->assertEquals( $expected_last, $order->get_billing_last_name() );

		$order->delete( true );
	}

	/**
	 * Data provider for name splitting tests.
	 *
	 * @return array<string, array{string, string, string}>
	 */
	public function data_provider_name_splitting(): array {
		return [
			'two parts'       => [ 'John Smith', 'John', 'Smith' ],
			'first name only' => [ 'John', 'John', '' ],
			'three parts'     => [ 'John Paul Smith', 'John', 'Paul Smith' ],
			'empty string'    => [ '', '', '' ],
		];
	}

	/**
	 * Test that billing name falls back to shipping_details.name when
	 * customer_details.name is null (as happens in real webhook payloads).
	 *
	 * @return void
	 */
	public function test_billing_name_falls_back_to_shipping_details_name() {
		$session = $this->build_checkout_session(
			[
				'customer_details' => (object) [
					'email'   => 'test@example.com',
					'name'    => null,
					'phone'   => '+12015550134',
					'address' => (object) [
						'line1'       => '1017 Wealthy Street Southeast',
						'line2'       => null,
						'city'        => 'Grand Rapids',
						'state'       => 'MI',
						'postal_code' => '49506',
						'country'     => 'US',
					],
				],
				'shipping_details' => (object) [
					'name'    => 'Radoslav Georgiev',
					'address' => (object) [
						'line1'       => '1017 Wealthy Street Southeast',
						'line2'       => null,
						'city'        => 'Grand Rapids',
						'state'       => 'MI',
						'postal_code' => '49506',
						'country'     => 'US',
					],
				],
			]
		);

		$order = $this->mapper->create_order_from_checkout_session( $session );

		$this->assertEquals( 'Radoslav', $order->get_billing_first_name() );
		$this->assertEquals( 'Georgiev', $order->get_billing_last_name() );

		$order->delete( true );
	}

	/**
	 * Test that billing name and shipping address fall back to
	 * collected_information.shipping_details when top-level
	 * shipping_details is absent.
	 *
	 * @return void
	 */
	public function test_addresses_fall_back_to_collected_information() {
		$session = $this->build_checkout_session(
			[
				'customer_details'      => (object) [
					'email'   => 'test@example.com',
					'name'    => null,
					'phone'   => '+12015550134',
					'address' => (object) [
						'line1'       => '1017 Wealthy Street Southeast',
						'line2'       => null,
						'city'        => 'Grand Rapids',
						'state'       => 'MI',
						'postal_code' => '49506',
						'country'     => 'US',
					],
				],
				'shipping_details'      => null,
				'collected_information' => (object) [
					'shipping_details' => (object) [
						'name'    => 'Radoslav Georgiev',
						'address' => (object) [
							'line1'       => '500 Market St',
							'line2'       => null,
							'city'        => 'San Francisco',
							'state'       => 'CA',
							'postal_code' => '94105',
							'country'     => 'US',
						],
					],
				],
			]
		);

		$order = $this->mapper->create_order_from_checkout_session( $session );

		// Billing name falls back to collected_information.shipping_details.name.
		$this->assertEquals( 'Radoslav', $order->get_billing_first_name() );
		$this->assertEquals( 'Georgiev', $order->get_billing_last_name() );

		// Shipping address comes from collected_information.shipping_details.
		$this->assertEquals( 'Radoslav', $order->get_shipping_first_name() );
		$this->assertEquals( 'Georgiev', $order->get_shipping_last_name() );
		$this->assertEquals( '500 Market St', $order->get_shipping_address_1() );
		$this->assertEquals( 'San Francisco', $order->get_shipping_city() );
		$this->assertEquals( 'CA', $order->get_shipping_state() );
		$this->assertEquals( '94105', $order->get_shipping_postcode() );
		$this->assertEquals( 'US', $order->get_shipping_country() );

		$order->delete( true );
	}

	/**
	 * Test that the billing address is mapped from customer_details.
	 *
	 * @return void
	 */
	public function test_billing_address_mapped_from_customer_details() {
		$session = $this->build_checkout_session(
			[
				'customer_details' => (object) [
					'email'   => 'billing@example.com',
					'name'    => 'Jane Doe',
					'phone'   => '+15551234567',
					'address' => (object) [
						'line1'       => '123 Main St',
						'line2'       => 'Apt 4B',
						'city'        => 'New York',
						'state'       => 'NY',
						'postal_code' => '10001',
						'country'     => 'US',
					],
				],
			]
		);

		$order = $this->mapper->create_order_from_checkout_session( $session );

		$this->assertEquals( 'Jane', $order->get_billing_first_name() );
		$this->assertEquals( 'Doe', $order->get_billing_last_name() );
		$this->assertEquals( 'billing@example.com', $order->get_billing_email() );
		$this->assertEquals( '+15551234567', $order->get_billing_phone() );
		$this->assertEquals( '123 Main St', $order->get_billing_address_1() );
		$this->assertEquals( 'Apt 4B', $order->get_billing_address_2() );
		$this->assertEquals( 'New York', $order->get_billing_city() );
		$this->assertEquals( 'NY', $order->get_billing_state() );
		$this->assertEquals( '10001', $order->get_billing_postcode() );
		$this->assertEquals( 'US', $order->get_billing_country() );

		$order->delete( true );
	}

	/**
	 * Test that the shipping address is mapped from shipping_details.
	 *
	 * @return void
	 */
	public function test_shipping_address_mapped_from_shipping_details() {
		$session = $this->build_checkout_session(
			[
				'shipping_details' => (object) [
					'name'    => 'Bob Jones',
					'address' => (object) [
						'line1'       => '456 Oak Ave',
						'line2'       => '',
						'city'        => 'Chicago',
						'state'       => 'IL',
						'postal_code' => '60601',
						'country'     => 'US',
					],
				],
			]
		);

		$order = $this->mapper->create_order_from_checkout_session( $session );

		$this->assertEquals( 'Bob', $order->get_shipping_first_name() );
		$this->assertEquals( 'Jones', $order->get_shipping_last_name() );
		$this->assertEquals( '456 Oak Ave', $order->get_shipping_address_1() );
		$this->assertEquals( 'Chicago', $order->get_shipping_city() );
		$this->assertEquals( 'IL', $order->get_shipping_state() );
		$this->assertEquals( '60601', $order->get_shipping_postcode() );
		$this->assertEquals( 'US', $order->get_shipping_country() );

		$order->delete( true );
	}

	/**
	 * Test that missing billing address throws an exception.
	 *
	 * @return void
	 */
	public function test_exception_thrown_when_billing_address_missing() {
		$session = $this->build_checkout_session(
			[
				'customer_details' => (object) [
					'email' => 'test@example.com',
					'name'  => 'Test',
					'phone' => null,
				],
			]
		);

		$this->expectException( Exception::class );
		$this->expectExceptionMessage( 'no billing address' );

		$this->mapper->create_order_from_checkout_session( $session );
	}

	/**
	 * Test that missing shipping details creates an order without shipping address (digital goods).
	 *
	 * @return void
	 */
	public function test_order_created_without_shipping_details() {
		$session = $this->build_checkout_session(
			[
				'shipping_details' => null,
			]
		);

		$order = $this->mapper->create_order_from_checkout_session( $session );

		$this->assertInstanceOf( \WC_Order::class, $order );
		$this->assertEmpty( $order->get_shipping_first_name() );
		$this->assertEmpty( $order->get_shipping_address_1() );
		$this->assertNotEmpty( $order->get_billing_first_name() );

		$order->delete( true );
	}

	/**
	 * Test that an order note is added when a shippable product has no shipping address.
	 *
	 * @return void
	 */
	public function test_order_note_added_when_shippable_product_has_no_shipping_address() {
		$session = $this->build_checkout_session(
			[ 'shipping_details' => null ],
			$this->default_product
		);

		$order = $this->mapper->create_order_from_checkout_session( $session );

		$notes    = wc_get_order_notes( [ 'order_id' => $order->get_id() ] );
		$contents = array_map( fn( $note ) => $note->content, $notes );

		$order->delete( true );

		$this->assertNotEmpty(
			array_filter( $contents, fn( $c ) => str_contains( $c, 'no shipping address was provided' ) )
		);
	}

	/**
	 * Test that no order note is added when a virtual product has no shipping address.
	 *
	 * @return void
	 */
	public function test_no_order_note_when_virtual_product_has_no_shipping_address() {
		$virtual_product = WC_Helper_Product::create_simple_product(
			true,
			[
				'virtual'       => true,
				'regular_price' => '10.00',
				'price'         => '10.00',
				'sku'           => 'MAPPER-VIRTUAL-' . uniqid(),
			]
		);

		$session = $this->build_checkout_session(
			[ 'shipping_details' => null ],
			$virtual_product
		);

		$order = $this->mapper->create_order_from_checkout_session( $session );

		$notes    = wc_get_order_notes( [ 'order_id' => $order->get_id() ] );
		$contents = array_map( fn( $note ) => $note->content, $notes );

		$order->delete( true );
		$virtual_product->delete( true );

		$this->assertEmpty(
			array_filter( $contents, fn( $c ) => str_contains( $c, 'no shipping address was provided' ) )
		);
	}

	/**
	 * Test that an exception is thrown when session ID is missing.
	 *
	 * @return void
	 */
	public function test_exception_thrown_when_session_id_missing() {
		$session = $this->build_checkout_session( [ 'id' => null ] );

		$this->expectException( Exception::class );
		$this->expectExceptionMessage( 'missing the id field' );

		$this->mapper->create_order_from_checkout_session( $session );
	}

	/**
	 * Test that an exception is thrown when payment intent ID is missing.
	 *
	 * @return void
	 */
	public function test_exception_thrown_when_payment_intent_id_missing() {
		$session = $this->build_checkout_session(
			[
				'payment_intent' => (object) [ 'id' => null ],
			]
		);

		$this->expectException( Exception::class );
		$this->expectExceptionMessage( 'missing the payment_intent id' );

		$this->mapper->create_order_from_checkout_session( $session );
	}

	/**
	 * Test that an exception is thrown when payment intent is null.
	 *
	 * @return void
	 */
	public function test_exception_thrown_when_payment_intent_null() {
		$session = $this->build_checkout_session(
			[
				'payment_intent' => null,
			]
		);

		$this->expectException( Exception::class );
		$this->expectExceptionMessage( 'missing the payment_intent id' );

		$this->mapper->create_order_from_checkout_session( $session );
	}

	/**
	 * Test that an exception is thrown when currency is missing.
	 *
	 * @return void
	 */
	public function test_exception_thrown_when_currency_missing() {
		$session = $this->build_checkout_session( [ 'currency' => null ] );

		$this->expectException( Exception::class );
		$this->expectExceptionMessage( 'missing the currency field' );

		$this->mapper->create_order_from_checkout_session( $session );
	}

	/**
	 * Test that an exception is thrown when line items are absent and API
	 * fetch is not available (simulated by providing empty line_items).
	 *
	 * @return void
	 */
	public function test_exception_thrown_when_line_items_empty() {
		$session = $this->build_checkout_session(
			[
				'line_items' => (object) [ 'data' => [] ],
			]
		);

		$this->expectException( Exception::class );
		$this->expectExceptionMessage( 'has no line items' );

		$this->mapper->create_order_from_checkout_session( $session );
	}

	/**
	 * Test that a session carrying a Stripe-side discount is rejected with an
	 * explicit error before the order is built.
	 */
	public function test_exception_thrown_for_discounted_session() {
		$session = $this->build_checkout_session(
			[
				'total_details' => (object) [
					'amount_shipping' => 0,
					'amount_tax'      => 0,
					'amount_discount' => 500,
				],
			]
		);

		$this->expectException( Exception::class );
		$this->expectExceptionMessage( 'discounts are not supported' );

		$this->mapper->create_order_from_checkout_session( $session );
	}

	/**
	 * Test creating an order with multiple line items.
	 *
	 * @return void
	 */
	public function test_multiple_line_items() {
		$product1 = WC_Helper_Product::create_simple_product(
			true,
			[
				'regular_price' => '10.00',
				'price'         => '10.00',
				'sku'           => 'MAPPER-MULTI-1-' . uniqid(),
			]
		);
		$product2 = WC_Helper_Product::create_simple_product(
			true,
			[
				'regular_price' => '20.00',
				'price'         => '20.00',
				'sku'           => 'MAPPER-MULTI-2-' . uniqid(),
			]
		);

		$session = $this->build_checkout_session(
			[
				'amount_total'    => 3000,
				'amount_subtotal' => 3000,
				'line_items'      => $this->build_line_items(
					[
						[
							'lookup_key'      => (string) $product1->get_sku(),
							'description'     => 'Product 1',
							'quantity'        => 1,
							'unit_amount'     => 1000,
							'amount_total'    => 1000,
							'amount_subtotal' => 1000,
							'amount_tax'      => 0,
						],
						[
							'lookup_key'      => (string) $product2->get_sku(),
							'description'     => 'Product 2',
							'quantity'        => 1,
							'unit_amount'     => 2000,
							'amount_total'    => 2000,
							'amount_subtotal' => 2000,
							'amount_tax'      => 0,
						],
					]
				),
				'total_details'   => (object) [
					'amount_shipping' => 0,
					'amount_tax'      => 0,
					'amount_discount' => 0,
				],
			]
		);

		$order = $this->mapper->create_order_from_checkout_session( $session );
		$items = $order->get_items();

		$this->assertCount( 2, $items );
		$this->assertEquals( '30.00', $order->get_total() );

		$order->delete( true );
		$product1->delete( true );
		$product2->delete( true );
	}

	/**
	 * Test that map_shipping is skipped when no shipping rate display name is present.
	 */
	public function test_order_created_without_shipping_when_no_rate_chosen() {
		$session = $this->build_checkout_session(
			[
				'shipping_cost' => null,
			]
		);

		$order = $this->mapper->create_order_from_checkout_session( $session );

		$shipping_items = $order->get_items( 'shipping' );
		$this->assertEquals( [], $shipping_items );

		$order->delete( true );
	}

	/**
	 * Test that map_shipping adds a WC_Order_Item_Shipping when a rate is available.
	 */
	public function test_order_includes_shipping_item_when_rate_chosen() {
		$zone = new \WC_Shipping_Zone();
		$zone->set_zone_name( 'US Shipping' );
		$zone->set_zone_order( 1 );
		$zone->save();
		$zone->add_location( 'US', 'country' );

		$instance_id = $zone->add_shipping_method( 'flat_rate' );
		$method      = \WC_Shipping_Zones::get_shipping_method( $instance_id );
		$option_key  = $method->get_instance_option_key();

		update_option(
			$option_key,
			[
				'title' => 'US Flat Rate',
				'cost'  => '5',
			]
		);

		\WC_Cache_Helper::get_transient_version( 'shipping', true );
		WC()->shipping()->reset_shipping();

		$wc_rate_id = 'flat_rate:' . $instance_id;

		$session = $this->build_checkout_session(
			[
				'amount_total'    => 1500,
				'amount_subtotal' => 1000,
				'total_details'   => (object) [
					'amount_shipping' => 500,
					'amount_tax'      => 0,
					'amount_discount' => 0,
				],
				'shipping_cost'   => (object) [
					'shipping_rate' => (object) [
						'display_name' => 'US Flat Rate',
						'metadata'     => (object) [ 'wc_rate_id' => $wc_rate_id ],
					],
				],
			]
		);

		// The webhook quoted the rate as a guest, so the recalculation must too.
		$captured_packages = [];
		$capture           = function ( $packages ) use ( &$captured_packages ) {
			$captured_packages = $packages;
			return $packages;
		};
		add_filter( 'woocommerce_shipping_packages', $capture );

		try {
			$order = $this->mapper->create_order_from_checkout_session( $session );
		} finally {
			remove_filter( 'woocommerce_shipping_packages', $capture );
		}
		$shipping_items = $order->get_items( 'shipping' );

		$this->assertSame( 0, $captured_packages[0]['user']['ID'] ?? null );
		$this->assertCount( 1, $shipping_items );

		$shipping_item = reset( $shipping_items );
		$this->assertEquals( 'US Flat Rate', $shipping_item->get_method_title() );
		$this->assertEquals( '15.00', $order->get_total() );

		$order->delete( true );
		$zone->delete();

		\WC_Cache_Helper::get_transient_version( 'shipping', true );
		WC()->shipping()->reset_shipping();
	}

	/**
	 * Test that calculate_totals() is called with tax calculation enabled.
	 */
	public function test_order_total_includes_tax_via_calculate_totals() {
		$original_calc_taxes = get_option( 'woocommerce_calc_taxes' );
		$original_tax_based  = get_option( 'woocommerce_tax_based_on' );

		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( 'woocommerce_tax_based_on', 'shipping' );

		$tax_rate_id = \WC_Tax::_insert_tax_rate(
			[
				'tax_rate_country'  => 'US',
				'tax_rate_state'    => 'CA',
				'tax_rate'          => '10.0000',
				'tax_rate_name'     => 'Test Tax',
				'tax_rate_priority' => 1,
				'tax_rate_compound' => 0,
				'tax_rate_shipping' => 0,
				'tax_rate_order'    => 0,
				'tax_rate_class'    => '',
			]
		);

		$session = $this->build_checkout_session(
			[
				'amount_total'    => 1100,
				'amount_subtotal' => 1000,
				'total_details'   => (object) [
					'amount_shipping' => 0,
					'amount_tax'      => 100,
					'amount_discount' => 0,
				],
			]
		);

		$order = $this->mapper->create_order_from_checkout_session( $session );

		$order_total = $order->get_total();
		$total_tax   = $order->get_total_tax();

		$order->delete( true );
		\WC_Tax::_delete_tax_rate( $tax_rate_id );

		update_option( 'woocommerce_calc_taxes', $original_calc_taxes );
		update_option( 'woocommerce_tax_based_on', $original_tax_based );

		// Order total should be 11.00 (10.00 + 1.00 tax).
		$this->assertEquals( '11.00', $order_total );
		$this->assertGreaterThan( 0, (float) $total_tax );
	}

	/**
	 * Test that a paid order is kept when prices include tax and the pre-tax price is not a whole cent.
	 *
	 * @dataProvider provide_tax_inclusive_sessions
	 *
	 * @param string[] $tax_rates    Tax rate percentages that apply to the product.
	 * @param string   $price        Product price, including tax.
	 * @param int      $quantity     Quantity bought.
	 * @param string   $currency     Session currency.
	 * @param int      $amount_total Line and session total charged by Stripe.
	 * @param int      $amount_tax   Tax included in the total, as rounded by Stripe.
	 */
	public function test_order_created_when_prices_include_tax( array $tax_rates, string $price, int $quantity, string $currency, int $amount_total, int $amount_tax ) {
		$this->enable_tax_inclusive_prices( $tax_rates );

		$order = $this->mapper->create_order_from_checkout_session(
			$this->build_tax_inclusive_session( $price, $quantity, $currency, $amount_total, $amount_tax )
		);

		$this->assertSame( 'processing', wc_get_order( $order->get_id() )->get_status() );
		$this->assertEqualsWithDelta( WC_Stripe_Helper::convert_from_stripe_amount( $amount_total, $currency ), (float) $order->get_total(), 0.0001 );
		$this->assertEqualsWithDelta( WC_Stripe_Helper::convert_from_stripe_amount( $amount_tax, $currency ), (float) $order->get_total_tax(), 0.0001 );
	}

	/**
	 * Data provider for test_order_created_when_prices_include_tax().
	 *
	 * @return array<string, array{string[], string, int, string, int, int}>
	 */
	public function provide_tax_inclusive_sessions(): array {
		return [
			'pre-tax price is a whole cent'     => [ [ '21.0000' ], '12.10', 1, 'usd', 1210, 210 ],
			'pre-tax price is not a whole cent' => [ [ '21.0000' ], '18.00', 1, 'usd', 1800, 312 ],
			'several units'                     => [ [ '21.0000' ], '9.99', 3, 'usd', 2997, 520 ],
			// 10.03 / 1.14975 = 8.7236; Stripe rounds 0.4362 and 0.8702 to 0.44 and 0.87, leaving 8.72.
			'two tax rates'                     => [ [ '5.0000', '9.9750' ], '10.03', 1, 'usd', 1003, 131 ],
		];
	}

	/**
	 * Test that a price that differs by a single cent is still rejected when prices include tax.
	 */
	public function test_exception_thrown_when_tax_inclusive_price_differs_by_a_cent() {
		$this->enable_tax_inclusive_prices( [ '21.0000' ] );

		$this->expectException( Exception::class );
		$this->expectExceptionMessage( 'mismatch' );

		// The product costs 18.01 by now, Stripe charged 18.00.
		$this->mapper->create_order_from_checkout_session(
			$this->build_tax_inclusive_session( '18.01', 1, 'usd', 1800, 312 )
		);
	}

	/**
	 * Test that price changes larger than the rounding tolerance are rejected even when they cancel out in the total.
	 */
	public function test_exception_thrown_when_tax_inclusive_price_changes_cancel_out() {
		$this->enable_tax_inclusive_prices( [ '21.0000' ] );

		// Stripe charged 18.00 for each product. They cost 18.03 and 17.97 by now,
		// so the order total still matches and only the line check can tell.
		$line_items = [];
		foreach ( [ '18.03', '17.97' ] as $index => $price ) {
			$product = WC_Helper_Product::create_simple_product(
				true,
				[
					'regular_price' => $price,
					'sku'           => 'tax-inclusive-product-' . $index,
				]
			);

			$line_items[] = [
				'lookup_key'   => $product->get_sku(),
				'quantity'     => 1,
				'amount_total' => 1800,
				'amount_tax'   => 312,
				'currency'     => 'usd',
			];
		}

		$session = $this->build_checkout_session(
			[
				'amount_total'    => 3600,
				'amount_subtotal' => 3600,
				'total_details'   => (object) [
					'amount_shipping' => 0,
					'amount_tax'      => 624,
					'amount_discount' => 0,
				],
				'line_items'      => $this->build_line_items( $line_items ),
			]
		);

		$this->expectException( Exception::class );
		$this->expectExceptionMessage( 'Line item price mismatch' );

		$this->mapper->create_order_from_checkout_session( $session );
	}

	/**
	 * Enables taxes, tax-inclusive prices and the given tax rates for US:CA.
	 *
	 * @param string[] $tax_rates Tax rate percentages.
	 */
	private function enable_tax_inclusive_prices( array $tax_rates ): void {
		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( 'woocommerce_prices_include_tax', 'yes' );

		foreach ( $tax_rates as $index => $tax_rate ) {
			\WC_Tax::_insert_tax_rate(
				[
					'tax_rate_country'  => 'US',
					'tax_rate_state'    => 'CA',
					'tax_rate'          => $tax_rate,
					'tax_rate_name'     => 'Test Tax ' . $index,
					'tax_rate_priority' => $index + 1,
					'tax_rate_compound' => 0,
					'tax_rate_shipping' => 0,
					'tax_rate_order'    => $index,
					'tax_rate_class'    => '',
				]
			);
		}
	}

	/**
	 * Builds a session for a single product whose price includes tax.
	 *
	 * @param string $price        Product price, including tax.
	 * @param int    $quantity     Quantity bought.
	 * @param string $currency     Session currency.
	 * @param int    $amount_total Total charged by Stripe.
	 * @param int    $amount_tax   Tax included in the total.
	 * @return WC_Stripe_Agentic_Checkout_Session The checkout session wrapper.
	 */
	private function build_tax_inclusive_session( string $price, int $quantity, string $currency, int $amount_total, int $amount_tax ): WC_Stripe_Agentic_Checkout_Session {
		$product = WC_Helper_Product::create_simple_product(
			true,
			[
				'regular_price' => $price,
				'sku'           => 'tax-inclusive-product',
			]
		);

		return $this->build_checkout_session(
			[
				'currency'        => $currency,
				'amount_total'    => $amount_total,
				'amount_subtotal' => $amount_total,
				'total_details'   => (object) [
					'amount_shipping' => 0,
					'amount_tax'      => $amount_tax,
					'amount_discount' => 0,
				],
				'line_items'      => $this->build_line_items(
					[
						[
							'lookup_key'   => $product->get_sku(),
							'quantity'     => $quantity,
							'amount_total' => $amount_total,
							'amount_tax'   => $amount_tax,
							'currency'     => $currency,
						],
					]
				),
			]
		);
	}

	/**
	 * Test that map_shipping matches by single available rate (priority 2 fallback).
	 *
	 * Uses a BR address/zone to avoid interference from leaked US zones.
	 */
	public function test_shipping_matched_by_single_available_rate() {
		$zone = new \WC_Shipping_Zone();
		$zone->set_zone_name( 'BR Shipping' );
		$zone->set_zone_order( 1 );
		$zone->save();
		$zone->add_location( 'BR', 'country' );

		$instance_id = $zone->add_shipping_method( 'flat_rate' );
		$method      = \WC_Shipping_Zones::get_shipping_method( $instance_id );

		update_option(
			$method->get_instance_option_key(),
			[
				'title' => 'Only Rate',
				'cost'  => '5',
			]
		);

		\WC_Cache_Helper::get_transient_version( 'shipping', true );
		WC()->shipping()->reset_shipping();

		$br_address = (object) [
			'line1'       => 'Rua Test 123',
			'line2'       => '',
			'city'        => 'Sao Paulo',
			'state'       => 'SP',
			'postal_code' => '01000-000',
			'country'     => 'BR',
		];

		// No wc_rate_id in metadata, and display name doesn't match — single rate fallback kicks in.
		$session = $this->build_checkout_session(
			[
				'amount_total'     => 1500,
				'amount_subtotal'  => 1000,
				'total_details'    => (object) [
					'amount_shipping' => 500,
					'amount_tax'      => 0,
					'amount_discount' => 0,
				],
				'customer_details' => (object) [
					'email'   => 'test@example.com',
					'name'    => 'Test User',
					'phone'   => '+1234567890',
					'address' => $br_address,
				],
				'shipping_details' => (object) [
					'name'    => 'Test User',
					'address' => $br_address,
				],
				'shipping_cost'    => (object) [
					'shipping_rate' => (object) [
						'display_name' => 'Some Other Name',
						'metadata'     => (object) [],
					],
				],
			]
		);

		$order          = $this->mapper->create_order_from_checkout_session( $session );
		$shipping_items = $order->get_items( 'shipping' );

		$this->assertCount( 1, $shipping_items );
		$shipping_item = reset( $shipping_items );
		$this->assertEquals( 'Only Rate', $shipping_item->get_method_title() );

		$order->delete( true );
		$zone->delete();

		\WC_Cache_Helper::get_transient_version( 'shipping', true );
		WC()->shipping()->reset_shipping();
	}

	/**
	 * Test that map_shipping matches by display name (priority 3 fallback).
	 */
	public function test_shipping_matched_by_display_name() {
		$zone = new \WC_Shipping_Zone();
		$zone->set_zone_name( 'US Shipping' );
		$zone->set_zone_order( 1 );
		$zone->save();
		$zone->add_location( 'US', 'country' );

		// Add two methods so single-rate fallback doesn't kick in.
		$instance_id_1 = $zone->add_shipping_method( 'flat_rate' );
		$method_1      = \WC_Shipping_Zones::get_shipping_method( $instance_id_1 );
		update_option(
			$method_1->get_instance_option_key(),
			[
				'title' => 'Standard Shipping',
				'cost'  => '5',
			]
		);

		$instance_id_2 = $zone->add_shipping_method( 'flat_rate' );
		$method_2      = \WC_Shipping_Zones::get_shipping_method( $instance_id_2 );
		update_option(
			$method_2->get_instance_option_key(),
			[
				'title' => 'Express Shipping',
				'cost'  => '15',
			]
		);

		\WC_Cache_Helper::get_transient_version( 'shipping', true );
		WC()->shipping()->reset_shipping();

		// Recalculate shipping to find the actual rate cost for Express Shipping.
		$shipping = WC()->shipping();
		$shipping->calculate_shipping(
			[
				[
					'contents'        => [],
					'contents_cost'   => 0,
					'applied_coupons' => [],
					'user'            => [ 'ID' => 0 ],
					'destination'     => [
						'country'  => 'US',
						'state'    => 'CA',
						'postcode' => '90210',
						'city'     => 'Anytown',
						'address'  => '',
					],
					'cart_subtotal'   => 0,
				],
			]
		);
		$rates        = $shipping->get_packages()[0]['rates'] ?? [];
		$express_cost = 0;
		foreach ( $rates as $rate ) {
			if ( 'Express Shipping' === $rate->get_label() ) {
				$express_cost = (int) ( $rate->get_cost() * 100 );
				break;
			}
		}

		// No wc_rate_id — falls through to display name match.
		$session = $this->build_checkout_session(
			[
				'amount_total'    => 1000 + $express_cost,
				'amount_subtotal' => 1000,
				'total_details'   => (object) [
					'amount_shipping' => $express_cost,
					'amount_tax'      => 0,
					'amount_discount' => 0,
				],
				'shipping_cost'   => (object) [
					'shipping_rate' => (object) [
						'display_name' => 'Express Shipping',
						'metadata'     => (object) [],
					],
				],
			]
		);

		$order          = $this->mapper->create_order_from_checkout_session( $session );
		$shipping_items = $order->get_items( 'shipping' );

		$this->assertCount( 1, $shipping_items );
		$shipping_item = reset( $shipping_items );
		$this->assertEquals( 'Express Shipping', $shipping_item->get_method_title() );

		$order->delete( true );
		$zone->delete();

		\WC_Cache_Helper::get_transient_version( 'shipping', true );
		WC()->shipping()->reset_shipping();
	}

	/**
	 * Falls back to a free-form shipping line built from the Stripe rate when
	 * WC returns no matching rate. Disables shipping entirely so the fallback
	 * path runs regardless of any zones leaked from prior tests.
	 */
	public function test_shipping_falls_back_to_free_form_line_when_no_match() {
		$original = get_option( 'woocommerce_ship_to_countries' );
		update_option( 'woocommerce_ship_to_countries', 'disabled' );

		\WC_Cache_Helper::get_transient_version( 'shipping', true );
		WC()->shipping()->reset_shipping();

		$session = $this->build_checkout_session(
			[
				// Default product is $10; add $9.99 shipping → $19.99 total.
				'amount_total'    => 1999,
				'amount_subtotal' => 1000,
				'total_details'   => (object) [
					'amount_shipping' => 999,
					'amount_tax'      => 0,
					'amount_discount' => 0,
				],
				'shipping_cost'   => (object) [
					'shipping_rate' => (object) [
						'display_name' => 'Nonexistent Method',
						'metadata'     => (object) [],
					],
				],
			]
		);

		try {
			$order = $this->mapper->create_order_from_checkout_session( $session );

			$shipping_items = $order->get_items( 'shipping' );
			$this->assertCount( 1, $shipping_items );

			$shipping_item = reset( $shipping_items );
			$this->assertEquals( 'Nonexistent Method', $shipping_item->get_method_title() );
			$this->assertEquals( 'stripe_agentic', $shipping_item->get_method_id() );
			$this->assertEqualsWithDelta( 9.99, (float) $shipping_item->get_total(), 0.001 );

			// The fallback should also leave a contextual note on the order so
			// support can spot why this order has a free-form shipping line.
			$notes      = wc_get_order_notes( [ 'order_id' => $order->get_id() ] );
			$note_texts = array_column( $notes, 'content' );
			$this->assertNotEmpty(
				array_filter(
					$note_texts,
					static function ( $content ) {
						return false !== strpos( $content, 'Nonexistent Method' )
							&& false !== strpos( $content, 'did not match any configured WooCommerce shipping method' );
					}
				),
				'Expected fallback order note mentioning the unmatched shipping rate.'
			);

			$order->delete( true );
		} finally {
			update_option( 'woocommerce_ship_to_countries', $original );
			\WC_Cache_Helper::get_transient_version( 'shipping', true );
			WC()->shipping()->reset_shipping();
		}
	}

	/**
	 * Recovers when WC shipping calculation throws an Error (not Exception):
	 * the outer mapper handler only catches Exception, so without the inner
	 * Throwable guard the order would be deleted instead of getting the
	 * free-form shipping line.
	 */
	public function test_shipping_falls_back_to_free_form_line_when_calculation_throws() {
		$thrower = static function () {
			throw new \Error( 'Simulated shipping method failure' );
		};
		add_filter( 'woocommerce_package_rates', $thrower );

		\WC_Cache_Helper::get_transient_version( 'shipping', true );
		WC()->shipping()->reset_shipping();

		$session = $this->build_checkout_session(
			[
				// Default product is $10; add $9.99 shipping → $19.99 total.
				'amount_total'    => 1999,
				'amount_subtotal' => 1000,
				'total_details'   => (object) [
					'amount_shipping' => 999,
					'amount_tax'      => 0,
					'amount_discount' => 0,
				],
				'shipping_cost'   => (object) [
					'shipping_rate' => (object) [
						'display_name' => 'Throwing Method',
						'metadata'     => (object) [],
					],
				],
			]
		);

		try {
			$order = $this->mapper->create_order_from_checkout_session( $session );

			$this->assertInstanceOf( WC_Order::class, $order );

			$shipping_items = $order->get_items( 'shipping' );
			$this->assertCount( 1, $shipping_items );

			$shipping_item = reset( $shipping_items );
			$this->assertEquals( 'Throwing Method', $shipping_item->get_method_title() );
			$this->assertEquals( 'stripe_agentic', $shipping_item->get_method_id() );
			$this->assertEqualsWithDelta( 9.99, (float) $shipping_item->get_total(), 0.001 );

			$order->delete( true );
		} finally {
			remove_filter( 'woocommerce_package_rates', $thrower );
			\WC_Cache_Helper::get_transient_version( 'shipping', true );
			WC()->shipping()->reset_shipping();
		}
	}

	/**
	 * Test that verify_order_total throws when the totals don't match.
	 */
	public function test_exception_thrown_when_order_total_mismatches_session() {
		$session = $this->build_checkout_session(
			[
				// Stripe says 99.99 but the product is 10.00 — mismatch.
				'amount_total'    => 9999,
				'amount_subtotal' => 9999,
				'total_details'   => (object) [
					'amount_shipping' => 0,
					'amount_tax'      => 0,
					'amount_discount' => 0,
				],
			]
		);

		$this->expectException( Exception::class );
		$this->expectExceptionMessage( 'total mismatch' );

		$this->mapper->create_order_from_checkout_session( $session );
	}

	/**
	 * Test that completion places a stock hold, reduces stock via
	 * payment_complete(), and leaves no lingering reservation.
	 */
	public function test_completion_reserves_and_reduces_stock() {
		update_option( 'woocommerce_manage_stock', 'yes' );
		$product = $this->create_managed_stock_product( 3 );
		$session = $this->build_stock_session( $product, 2 );

		$order = $this->mapper->create_order_from_checkout_session( $session );

		$this->assertEquals( OrderStatus::PROCESSING, $order->get_status() );
		$this->assertSame( 1, wc_get_product( $product->get_id() )->get_stock_quantity() );
		$this->assertSame( 0, (int) wc_get_held_stock_quantity( wc_get_product( $product->get_id() ) ) );

		$order->delete( true );
		$product->delete( true );
	}

	/**
	 * Regression test for the concurrent-session oversell race: when another
	 * order already holds the last unit, completion must park the paid order
	 * on-hold with the transaction id, leaving stock untouched.
	 */
	public function test_completion_holds_order_when_stock_already_reserved_by_concurrent_order() {
		update_option( 'woocommerce_manage_stock', 'yes' );
		$product = $this->create_managed_stock_product( 1 );

		// Simulate the concurrent session that won the race.
		$competing = wc_create_order( [ 'status' => OrderStatus::PENDING ] );
		$competing->add_product( wc_get_product( $product->get_id() ), 1 );
		$competing->save();
		( new \Automattic\WooCommerce\Checkout\Helpers\ReserveStock() )->reserve_stock_for_order( $competing, 10 );

		$session = $this->build_stock_session( $product, 1 );
		$order   = $this->mapper->create_order_from_checkout_session( $session );

		$this->assertEquals( OrderStatus::ON_HOLD, $order->get_status() );
		$this->assertSame( 1, wc_get_product( $product->get_id() )->get_stock_quantity(), 'Stock must not be reduced for the oversold order.' );
		$this->assertSame( 'pi_test_456', $order->get_transaction_id() );

		$notes = wc_get_order_notes( [ 'order_id' => $order->get_id() ] );
		$this->assertNotEmpty(
			array_filter(
				$notes,
				static function ( $note ) {
					return false !== strpos( $note->content, 'stock could not be secured' );
				}
			),
			'The on-hold order must carry a note explaining the stock failure.'
		);

		// Cancelling the parked order must not restock units that were never
		// taken — the reason woocommerce_payment_complete_reduce_order_stock
		// (not woocommerce_can_reduce_order_stock) suppresses the reduction.
		$order->update_status( OrderStatus::CANCELLED );
		$this->assertSame( 1, wc_get_product( $product->get_id() )->get_stock_quantity(), 'Cancelling must not restock never-taken units.' );

		$order->delete( true );
		$competing->delete( true );
		$product->delete( true );
	}

	/**
	 * Test that a non-ReserveStockException failure inside the reservation
	 * (e.g. a third-party callback) also parks the paid order on-hold instead
	 * of escaping with neither payment_complete() nor the fallback run.
	 */
	public function test_completion_holds_order_when_reservation_throws_generic_error() {
		update_option( 'woocommerce_manage_stock', 'yes' );
		$product = $this->create_managed_stock_product( 3 );
		$session = $this->build_stock_session( $product, 1 );

		$thrower = static function () {
			throw new RuntimeException( 'third-party callback failure' );
		};
		add_filter( 'woocommerce_order_hold_stock_minutes', $thrower );

		try {
			$order = $this->mapper->create_order_from_checkout_session( $session );
		} finally {
			remove_filter( 'woocommerce_order_hold_stock_minutes', $thrower );
		}

		$this->assertEquals( OrderStatus::ON_HOLD, $order->get_status() );
		$this->assertSame( 3, wc_get_product( $product->get_id() )->get_stock_quantity() );
		$this->assertSame( 'pi_test_456', $order->get_transaction_id() );

		$order->delete( true );
		$product->delete( true );
	}

	/**
	 * Test that completing more units than are in stock parks the order
	 * on-hold instead of driving stock negative.
	 */
	public function test_completion_holds_order_when_stock_insufficient() {
		update_option( 'woocommerce_manage_stock', 'yes' );
		$product = $this->create_managed_stock_product( 1 );
		$session = $this->build_stock_session( $product, 2 );

		$order = $this->mapper->create_order_from_checkout_session( $session );

		$this->assertEquals( OrderStatus::ON_HOLD, $order->get_status() );
		$this->assertSame( 1, wc_get_product( $product->get_id() )->get_stock_quantity(), 'Stock must not go negative.' );

		$order->delete( true );
		$product->delete( true );
	}

	/**
	 * Test that backorder-enabled products complete normally and may go negative.
	 */
	public function test_completion_allows_backordered_products() {
		update_option( 'woocommerce_manage_stock', 'yes' );
		$product = $this->create_managed_stock_product( 1, [ 'backorders' => 'yes' ] );
		$session = $this->build_stock_session( $product, 3 );

		$order = $this->mapper->create_order_from_checkout_session( $session );

		$this->assertEquals( OrderStatus::PROCESSING, $order->get_status() );
		$this->assertSame( -2, wc_get_product( $product->get_id() )->get_stock_quantity() );

		$order->delete( true );
		$product->delete( true );
	}

	/**
	 * Creates a managed-stock product priced at 10.00.
	 *
	 * @param int   $stock Stock quantity.
	 * @param array $extra Additional product props.
	 * @return \WC_Product
	 */
	private function create_managed_stock_product( int $stock, array $extra = [] ): \WC_Product {
		return WC_Helper_Product::create_simple_product(
			true,
			array_merge(
				[
					'regular_price'  => '10.00',
					'price'          => '10.00',
					'sku'            => 'MAPPER-STOCK-' . uniqid(),
					'manage_stock'   => true,
					'stock_quantity' => $stock,
				],
				$extra
			)
		);
	}

	/**
	 * Builds a session for $quantity units of a 10.00 product with matching totals.
	 *
	 * @param \WC_Product $product  The product to order.
	 * @param int         $quantity Units to order.
	 * @return WC_Stripe_Agentic_Checkout_Session
	 */
	private function build_stock_session( \WC_Product $product, int $quantity ): WC_Stripe_Agentic_Checkout_Session {
		$amount = 1000 * $quantity;

		return $this->build_checkout_session(
			[
				'amount_total'    => $amount,
				'amount_subtotal' => $amount,
				'line_items'      => $this->build_line_items(
					[
						[
							'lookup_key'      => (string) $product->get_sku(),
							'quantity'        => $quantity,
							'unit_amount'     => 1000,
							'amount_total'    => $amount,
							'amount_subtotal' => $amount,
							'amount_tax'      => 0,
						],
					]
				),
			],
			$product
		);
	}

	/**
	 * Builds a Stripe checkout session wrapper for testing.
	 *
	 * @param array<string, mixed>  $overrides Fields to override on the default session.
	 * @param \WC_Product|null      $product   Product to use for the default line item. Defaults to $this->default_product.
	 * @return WC_Stripe_Agentic_Checkout_Session The checkout session wrapper.
	 */
	private function build_checkout_session( array $overrides = [], ?\WC_Product $product = null ): WC_Stripe_Agentic_Checkout_Session {
		$product  = $product ?? $this->default_product;
		$defaults = [
			'id'               => 'cs_test_123',
			'payment_intent'   => (object) [ 'id' => 'pi_test_456' ],
			'customer'         => 'cus_test_789',
			'customer_email'   => 'test@example.com',
			'currency'         => 'usd',
			'amount_total'     => 1000,
			'amount_subtotal'  => 1000,
			'customer_details' => (object) [
				'email'   => 'test@example.com',
				'name'    => 'John Smith',
				'phone'   => '+1234567890',
				'address' => (object) [
					'line1'       => '123 Main St',
					'line2'       => '',
					'city'        => 'Anytown',
					'state'       => 'CA',
					'postal_code' => '90210',
					'country'     => 'US',
				],
			],
			'shipping_details' => (object) [
				'name'    => 'John Smith',
				'address' => (object) [
					'line1'       => '123 Main St',
					'line2'       => '',
					'city'        => 'Anytown',
					'state'       => 'CA',
					'postal_code' => '90210',
					'country'     => 'US',
				],
			],
			'total_details'    => (object) [
				'amount_shipping' => 0,
				'amount_tax'      => 0,
				'amount_discount' => 0,
			],
			'line_items'       => $this->build_line_items(
				[
					[
						'lookup_key'      => (string) $product->get_sku(),
						'description'     => 'Default Product',
						'quantity'        => 1,
						'unit_amount'     => 1000,
						'amount_total'    => 1000,
						'amount_subtotal' => 1000,
						'amount_tax'      => 0,
					],
				]
			),
		];

		$merged = array_merge( $defaults, $overrides );

		return new WC_Stripe_Agentic_Checkout_Session( (object) $merged );
	}

	/**
	 * Builds a line items object from an array of item data.
	 *
	 * @param array<int, array<string, mixed>> $items Array of item configurations.
	 * @return object The line items object with data array.
	 */
	private function build_line_items( array $items ): object {
		$data = [];

		foreach ( $items as $index => $item ) {
			$data[] = (object) [
				'id'              => $item['id'] ?? 'li_test_' . $index,
				'description'     => $item['description'] ?? 'Test Product',
				'quantity'        => $item['quantity'] ?? 1,
				'amount_total'    => $item['amount_total'] ?? 0,
				'amount_subtotal' => $item['amount_subtotal'] ?? $item['amount_total'] ?? 0,
				'amount_tax'      => $item['amount_tax'] ?? 0,
				'price'           => (object) [
					'unit_amount'        => $item['unit_amount'] ?? 0,
					'external_reference' => $item['lookup_key'] ?? null,
					'currency'           => $item['currency'] ?? 'usd',
				],
			];
		}

		return (object) [ 'data' => $data ];
	}

	/**
	 * Data provider for non-positive line item quantities whose amounts are
	 * internally consistent, so the price reconciliation alone would pass.
	 *
	 * @return array<string, array{quantity: int, amount: int}>
	 */
	public function non_positive_quantity_provider(): array {
		return [
			'zero quantity'     => [
				'quantity' => 0,
				'amount'   => 0,
			],
			'negative quantity' => [
				'quantity' => -2,
				'amount'   => -2000,
			],
		];
	}

	/**
	 * Test that a line item with a non-positive quantity throws even when its
	 * amounts reconcile with the catalog price.
	 *
	 * @dataProvider non_positive_quantity_provider
	 */
	public function test_exception_thrown_for_non_positive_quantity( int $quantity, int $amount ) {
		$session = $this->build_checkout_session(
			[
				'amount_total'    => $amount,
				'amount_subtotal' => $amount,
				'line_items'      => $this->build_line_items(
					[
						[
							'lookup_key'      => (string) $this->default_product->get_sku(),
							'quantity'        => $quantity,
							'unit_amount'     => 1000,
							'amount_total'    => $amount,
							'amount_subtotal' => $amount,
							'amount_tax'      => 0,
						],
					]
				),
			]
		);

		$this->expectException( Exception::class );
		$this->expectExceptionMessage( 'invalid quantity' );

		$this->mapper->create_order_from_checkout_session( $session );
	}

	/**
	 * Test that map_shipping's package carries the order's contents, so a
	 * quantity-based flat rate expression ('2 * [qty]') resolves to the chosen
	 * WC rate instead of falling back to a free-form shipping line.
	 */
	public function test_shipping_rate_cost_uses_package_contents() {
		$zone = new \WC_Shipping_Zone();
		$zone->set_zone_name( 'US Shipping' );
		$zone->set_zone_order( 1 );
		$zone->save();
		$zone->add_location( 'US', 'country' );

		$instance_id = $zone->add_shipping_method( 'flat_rate' );
		$method      = \WC_Shipping_Zones::get_shipping_method( $instance_id );

		update_option(
			$method->get_instance_option_key(),
			[
				'title' => 'US Per-Item Rate',
				'cost'  => '2 * [qty]',
			]
		);

		\WC_Cache_Helper::get_transient_version( 'shipping', true );
		WC()->shipping()->reset_shipping();

		$wc_rate_id = 'flat_rate:' . $instance_id;

		// 2 × 10.00 items + 2 × 2.00 per-item shipping = 24.00.
		$session = $this->build_checkout_session(
			[
				'amount_total'    => 2400,
				'amount_subtotal' => 2000,
				'line_items'      => $this->build_line_items(
					[
						[
							'lookup_key'      => (string) $this->default_product->get_sku(),
							'description'     => 'Default Product',
							'quantity'        => 2,
							'unit_amount'     => 1000,
							'amount_total'    => 2000,
							'amount_subtotal' => 2000,
							'amount_tax'      => 0,
						],
					]
				),
				'total_details'   => (object) [
					'amount_shipping' => 400,
					'amount_tax'      => 0,
					'amount_discount' => 0,
				],
				'shipping_cost'   => (object) [
					'shipping_rate' => (object) [
						'display_name' => 'US Per-Item Rate',
						'metadata'     => (object) [ 'wc_rate_id' => $wc_rate_id ],
					],
				],
			]
		);

		$order          = $this->mapper->create_order_from_checkout_session( $session );
		$shipping_items = $order->get_items( 'shipping' );

		$this->assertCount( 1, $shipping_items );

		$shipping_item = reset( $shipping_items );
		// A matched WC rate keeps its method_id; the free-form fallback would be 'stripe_agentic'.
		$this->assertEquals( 'flat_rate', $shipping_item->get_method_id() );
		$this->assertSame( 4.0, (float) $shipping_item->get_total() );
		$this->assertEquals( '24.00', $order->get_total() );

		$order->delete( true );
		$zone->delete();

		\WC_Cache_Helper::get_transient_version( 'shipping', true );
		WC()->shipping()->reset_shipping();
	}
}
