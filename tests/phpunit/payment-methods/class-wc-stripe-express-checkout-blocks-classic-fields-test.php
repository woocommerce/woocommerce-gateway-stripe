<?php

/**
 * Tests for required classic custom fields on express checkout requests.
 * The tests rely on express checkout hooks to ensure the request detection
 * and hook wiring are covered.
 *
 * @package WooCommerce/Stripe/WC_Stripe_Express_Checkout_Custom_Fields
 */
class WC_Stripe_Express_Checkout_Blocks_Classic_Fields_Test extends WP_UnitTestCase {
	private const BLOCK_CHECKOUT_PAGE   = '<!-- wp:woocommerce/checkout --><div class="wp-block-woocommerce-checkout"></div><!-- /wp:woocommerce/checkout -->';
	private const CLASSIC_CHECKOUT_PAGE = '<!-- wp:shortcode -->[woocommerce_checkout]<!-- /wp:shortcode -->';

	/**
	 * Express checkout requests against a store with one required classic custom field.
	 *
	 * @return array[]
	 */
	public function provide_express_checkout_requests() {
		$classic_payload = static function ( $custom_checkout_data, $ship_to_different_address ) {
			return [
				'wc-stripe/express-checkout' => [
					'custom_checkout_data'      => wp_json_encode( $custom_checkout_data ),
					'ship_to_different_address' => $ship_to_different_address,
				],
			];
		};

		return [
			// The checkout block never renders fields from the classic filter, and
			// its express checkout sends no classic payload.
			'block checkout page, classic-only billing field' => [
				self::BLOCK_CHECKOUT_PAGE,
				'billing',
				'billing_vat_number',
				'VAT number',
				[],
				null,
			],
			// The classic form still submits the hidden shipping input, blank.
			'classic checkout page, shipping section unused'  => [
				self::CLASSIC_CHECKOUT_PAGE,
				'shipping',
				'shipping_delivery_reference',
				'Delivery reference',
				$classic_payload( [ 'shipping_delivery_reference' => '' ], false ),
				null,
			],
			// When the classic shipping section is expanded, the custom field should be required.
			'classic checkout page, shipping section in use'  => [
				self::CLASSIC_CHECKOUT_PAGE,
				'shipping',
				'shipping_delivery_reference',
				'Delivery reference',
				$classic_payload( [ 'shipping_delivery_reference' => '' ], true ),
				'Delivery reference is a required field.',
			],
		];
	}

	/**
	 * An express checkout order must only require classic fields that
	 * were shown to the shopper.
	 *
	 * @dataProvider provide_express_checkout_requests
	 * @param string      $checkout_page_content Content of the store's checkout page.
	 * @param string      $fieldset              Classic checkout fieldset holding the required field.
	 * @param string      $field_key             Key of the required field.
	 * @param string      $field_label           Label of the required field.
	 * @param array       $extensions            Extensions data to send in the request.
	 * @param string|null $expected_error        Expected error message, or null when no error is expected.
	 * @return void
	 */
	public function test_express_checkout_only_refused_for_fields_the_shopper_was_shown( $checkout_page_content, $fieldset, $field_key, $field_label, $extensions, $expected_error ) {
		$wc_stripe         = WC_Stripe::get_instance();
		$original_settings = $wc_stripe->get_settings();
		$wc_stripe->update_settings(
			[
				'enabled'              => 'yes',
				'testmode'             => 'yes',
				'test_publishable_key' => 'pk_test_123',
			]
		);

		$original_checkout_page_id = get_option( 'woocommerce_checkout_page_id' );
		$checkout_page_id          = self::factory()->post->create(
			[
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_content' => $checkout_page_content,
			]
		);
		update_option( 'woocommerce_checkout_page_id', $checkout_page_id );

		$required_field = static function ( $fields ) use ( $fieldset, $field_key, $field_label ) {
			$fields[ $fieldset ][ $field_key ] = [
				'type'     => 'text',
				'label'    => $field_label,
				'required' => true,
			];
			return $fields;
		};
		add_filter( 'woocommerce_checkout_fields', $required_field );
		add_filter( 'woocommerce_cart_needs_shipping_address', '__return_true' );
		WC()->checkout()->checkout_fields = null;

		// Mark the request as coming from express checkout.
		$previous_rest_route                               = $GLOBALS['wp']->query_vars['rest_route'] ?? null;
		$GLOBALS['wp']->query_vars['rest_route']           = '/wc/store/v1/checkout';
		$_SERVER['HTTP_X_WCSTRIPE_EXPRESS_CHECKOUT']       = 'true';
		$_SERVER['HTTP_X_WCSTRIPE_EXPRESS_CHECKOUT_NONCE'] = wp_create_nonce( 'wc_store_api_express_checkout' );

		$ajax_handler = $this->getMockBuilder( WC_Stripe_Express_Checkout_Ajax_Handler::class )
			->disableOriginalConstructor()
			->getMock();
		$gateway      = $this->getMockBuilder( WC_Stripe_UPE_Payment_Gateway::class )
			->disableOriginalConstructor()
			->getMock();
		$helper       = $this->getMockBuilder( WC_Stripe_Express_Checkout_Helper::class )
			->setConstructorArgs( [ $gateway ] )
			->onlyMethods( [ 'is_express_checkout_enabled' ] )
			->getMock();
		$helper->method( 'is_express_checkout_enabled' )->willReturn( true );

		$element = new WC_Stripe_Express_Checkout_Element( $ajax_handler, $helper );
		$element->init();

		$request = new \WP_REST_Request( 'POST', '/wc/store/v1/checkout' );
		$request->set_param( 'extensions', $extensions );
		$order = WC_Helper_Order::create_order();

		$error = null;
		try {
			do_action( 'woocommerce_store_api_checkout_update_order_from_request', $order, $request );
		} catch ( Exception $e ) {
			$error = $e->getMessage();
		} finally {
			unset( $_SERVER['HTTP_X_WCSTRIPE_EXPRESS_CHECKOUT'], $_SERVER['HTTP_X_WCSTRIPE_EXPRESS_CHECKOUT_NONCE'] );
			$GLOBALS['wp']->query_vars['rest_route'] = $previous_rest_route;
			remove_filter( 'woocommerce_cart_needs_shipping_address', '__return_true' );
			remove_filter( 'woocommerce_checkout_fields', $required_field );
			WC()->checkout()->checkout_fields = null;
			update_option( 'woocommerce_checkout_page_id', $original_checkout_page_id );
			wp_delete_post( $checkout_page_id, true );
			$wc_stripe->update_settings( $original_settings );
		}

		$this->assertSame( $expected_error, $error );
	}
}
