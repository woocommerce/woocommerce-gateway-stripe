<?php

/**
 * Billing persistence when changing a subscription's payment method.
 */
class WC_Stripe_Subscription_Billing_Test extends WP_UnitTestCase {
	/** @var WC_Subscription */
	private $subscription;

	/** @var WC_Stripe_UPE_Payment_Gateway */
	private $gateway;

	/** @var int */
	private $customer_id;

	/** @var array */
	private $customer_billing;

	public function set_up(): void {
		parent::set_up();
		$this->customer_id = $this->factory->user->create( [ 'role' => 'customer' ] );
		wp_set_current_user( $this->customer_id );
		$this->subscription = new WC_Subscription( WC_Helper_Order::create_order()->get_id() );
		$this->subscription->set_customer_id( $this->customer_id );
		$this->subscription->set_address(
			[
				'first_name' => 'Mary Jane',
				'last_name'  => 'Van Doe',
				'email'      => 'old@example.com',
				'phone'      => '123456789',
				'company'    => 'Original company',
				'address_1'  => 'Old street',
				'address_2'  => 'Apartment 2',
				'city'       => 'New York',
				'state'      => 'NY',
				'postcode'   => '10001',
				'country'    => 'US',
			],
			'billing'
		);
		$this->subscription->set_payment_method( 'stripe' );
		$this->subscription->save();
		$customer = new WC_Customer( $this->customer_id );
		foreach ( $this->subscription->get_address( 'billing' ) as $field => $value ) {
			$customer->{ 'set_billing_' . $field }( $value );
		}
		$customer->set_billing_email( 'customer@example.com' );
		$customer->set_billing_address_1( 'Customer street' );
		$customer->set_billing_city( 'Boston' );
		$customer->set_billing_state( 'MA' );
		$customer->set_billing_postcode( '02110' );
		$customer->save();
		$this->customer_billing = $customer->get_billing();
		WC_Subscriptions::set_wcs_get_subscription( fn() => $this->subscription );

		$this->gateway     = $this->getMockBuilder( WC_Stripe_UPE_Payment_Gateway::class )
			->disableOriginalConstructor()
			->onlyMethods( [ 'prepare_payment_information_from_request', 'validate_selected_payment_method_type', 'stripe_request', 'process_setup_intent_for_order', 'get_return_url', 'get_redirect_url', 'get_upe_gateway_id_for_order', 'create_token_from_setup_intent' ] )
			->getMock();
		$this->gateway->id = 'stripe';
		$this->gateway->method( 'get_return_url' )->willReturn( 'https://example.org/subscription' );
		$this->gateway->method( 'get_redirect_url' )->willReturn( 'https://example.org/confirm' );
		$this->gateway->method( 'get_upe_gateway_id_for_order' )->willReturn( 'stripe' );
	}

	public function tear_down(): void {
		WC_Subscriptions::set_wcs_get_subscription( null );
		unset( $_POST['express_checkout_type'], $_POST['wc-stripe-payment-token'], $_POST['order_id'], $_POST['intent_id'], $_REQUEST['_ajax_nonce'] );
		Ajax_Test_Helper::remove_hooks();
		parent::tear_down();
	}

	/** @dataProvider provide_billing_details */
	public function test_billing_details_are_persisted_without_erasing_omitted_fields( $details, array $changes ): void {
		$original   = $this->subscription->get_address( 'billing' );
		$shipping   = $this->subscription->get_address( 'shipping' );
		$user_email = get_userdata( $this->customer_id )->user_email;
		$this->gateway->update_subscription_billing_details( $this->subscription, (object) [ 'billing_details' => $details ] );
		$saved    = new WC_Subscription( $this->subscription->get_id() );
		$customer = new WC_Customer( $this->customer_id );
		$this->assertSame( array_merge( $original, $changes ), $saved->get_address( 'billing' ) );
		$this->assertSame( $this->customer_billing, $customer->get_billing() );
		$this->assertSame( $shipping, $saved->get_address( 'shipping' ) );
		$this->assertSame( $user_email, get_userdata( $this->customer_id )->user_email );
	}

	public function provide_billing_details(): array {
		return [
			'full details'                  => [
				(object) [
					'name'    => 'John Smith',
					'email'   => 'new@example.com',
					'phone'   => '987654321',
					'address' => (object) [
						'line1'       => 'New street',
						'line2'       => 'Unit 3',
						'city'        => 'Boston',
						'state'       => 'MA',
						'postal_code' => '02110',
						'country'     => 'US',
					],
				],
				[
					'first_name' => 'John',
					'last_name'  => 'Smith',
					'email'      => 'new@example.com',
					'phone'      => '987654321',
					'address_1'  => 'New street',
					'address_2'  => 'Unit 3',
					'city'       => 'Boston',
					'state'      => 'MA',
					'postcode'   => '02110',
				],
			],
			'partial details'               => [
				(object) [
					'address' => (object) [
						'postal_code' => '10002',
						'line1'       => null,
						'line2'       => '',
					],
					'phone'   => '',
				],
				[ 'postcode' => '10002' ],
			],
			'unchanged compound name'       => [ (object) [ 'name' => 'Mary Jane Van Doe' ], [] ],
			'single name'                   => [
				(object) [ 'name' => 'Alex' ],
				[
					'first_name' => 'Alex',
					'last_name'  => '',
				],
			],
			'invalid email and field types' => [
				(object) [
					'email'   => 'invalid',
					'phone'   => [],
					'name'    => [],
					'address' => (object) [ 'line1' => [] ],
				],
				[],
			],
			'missing details'               => [ null, [] ],
		];
	}

	public function test_billing_update_leaves_related_orders_and_other_subscriptions_unchanged(): void {
		$parent = WC_Helper_Order::create_order();
		$parent->set_customer_id( $this->customer_id );
		$parent->set_billing_email( 'historical@example.com' );
		$parent->save();
		$sibling = new WC_Subscription( WC_Helper_Order::create_order()->get_id() );
		$sibling->set_customer_id( $this->customer_id );
		$sibling->set_billing_email( 'sibling@example.com' );
		$sibling->save();
		$this->subscription->set_parent_id( $parent->get_id() );
		$this->subscription->save();
		$_POST['update_all_subscriptions_payment_method'] = '1';
		try {
			$this->gateway->update_subscription_billing_details( $this->subscription, (object) [ 'billing_details' => (object) [ 'email' => 'new@example.com' ] ] );
		} finally {
			unset( $_POST['update_all_subscriptions_payment_method'] );
		}
		$this->assertSame( 'historical@example.com', ( new WC_Order( $parent->get_id() ) )->get_billing_email() );
		$this->assertSame( 'sibling@example.com', ( new WC_Subscription( $sibling->get_id() ) )->get_billing_email() );
	}

	public function test_billing_save_failure_does_not_throw_a_payment_error(): void {
		$subscription = $this->getMockBuilder( WC_Subscription::class )
			->setConstructorArgs( [ $this->subscription->get_id() ] )
			->onlyMethods( [ 'save' ] )->getMock();
		$subscription->method( 'save' )->willThrowException( new Exception( 'Database unavailable' ) );
		wc_clear_notices();
		$this->gateway->update_subscription_billing_details( $subscription, (object) [ 'billing_details' => (object) [ 'email' => 'new@example.com' ] ] );
		$this->assertSame( 1, wc_notice_count( 'notice' ) );
		$this->assertSame( 0, wc_notice_count( 'error' ) );
		$this->assertSame( 'old@example.com', ( new WC_Subscription( $subscription->get_id() ) )->get_billing_email() );
	}

	/** @dataProvider provide_payment_changes */
	public function test_payment_change_updates_billing_only_after_success( string $status, bool $saved, bool $express, bool $expected_update, bool $expected_pending ): void {
		$this->subscription->update_meta_data( '_wc_stripe_billing_update_intent', 'seti_older_attempt' );
		$this->subscription->save();
		if ( $express ) {
			$_POST['express_checkout_type'] = 'apple_pay';
		}
		$this->gateway->method( 'prepare_payment_information_from_request' )->willReturn(
			[
				'payment_method'                => 'pm_new',
				'selected_payment_type'         => 'card',
				'save_payment_method_to_store'  => false,
				'is_using_saved_payment_method' => $saved,
				'customer'                      => 'cus_owner',
				'token'                         => false,
			]
		);
		$this->gateway->method( 'stripe_request' )->willReturn( (object) [ 'billing_details' => (object) [ 'email' => 'new@example.com' ] ] );
		if ( 'error' === $status ) {
			$this->gateway->method( 'process_setup_intent_for_order' )->willThrowException( new WC_Stripe_Exception( 'setup_failed', 'Setup failed' ) );
		} else {
			$this->gateway->method( 'process_setup_intent_for_order' )->willReturn(
				(object) [
					'id'     => 'seti_current',
					'status' => $status,
				]
			);
		}
		$intercept_redirect = function () {
			throw new RuntimeException( 'confirmation_redirect' );
		};
		add_filter( 'wp_redirect', $intercept_redirect );
		try {
			$result = $this->gateway->process_change_subscription_payment_with_deferred_intent( $this->subscription->get_id() );
			$this->assertSame( 'error' === $status ? 'failure' : 'success', $result['result'] );
		} catch ( RuntimeException $e ) {
			$this->assertSame( 'confirmation_redirect', $e->getMessage() );
			$this->assertSame( 'requires_action', $status );
		} finally {
			remove_filter( 'wp_redirect', $intercept_redirect );
		}
		$saved_subscription = new WC_Subscription( $this->subscription->get_id() );
		$this->assertSame( $expected_update ? 'new@example.com' : 'old@example.com', $saved_subscription->get_billing_email() );
		$this->assertSame( $this->customer_billing, ( new WC_Customer( $this->customer_id ) )->get_billing() );
		$expected_marker = 'error' === $status ? 'seti_older_attempt' : ( $expected_pending ? 'seti_current' : '' );
		$this->assertSame( $expected_marker, $saved_subscription->get_meta( '_wc_stripe_billing_update_intent' ) );
	}

	public function provide_payment_changes(): array {
		return [
			'new card success'                   => [ 'succeeded', false, false, true, false ],
			'saved card success'                 => [ 'succeeded', true, false, false, false ],
			'wallet success'                     => [ 'succeeded', false, true, false, false ],
			'new card requires authentication'   => [ 'requires_action', false, false, false, true ],
			'saved card requires authentication' => [ 'requires_action', true, false, false, false ],
			'wallet requires authentication'     => [ 'requires_action', false, true, false, false ],
			'processing'                         => [ 'processing', false, false, false, false ],
			'failed setup'                       => [ 'error', false, false, false, false ],
		];
	}

	/** @dataProvider provide_confirmations */
	public function test_confirmation_updates_only_the_pending_successful_change( string $marker, string $status, string $payment_method_id, bool $owner, bool $valid_nonce, bool $expected_update, string $response_source = 'token', ?string $intent_payment_method_id = null ): void {
		wc_clear_notices();
		$this->subscription->update_meta_data( '_wc_stripe_billing_update_intent', $marker );
		$this->subscription->save();
		$token = new WC_Stripe_Payment_Token_CC();
		$token->set_gateway_id( 'stripe' );
		$token->set_token( 'pm_new' );
		if ( 'token' === $response_source ) {
			$this->gateway->method( 'create_token_from_setup_intent' )->willReturnCallback(
				static function ( $intent_id, $user, $subscription, $result ) use ( $token, $status, $payment_method_id, $intent_payment_method_id ) {
					$result->setup_intent   = (object) [
						'status'         => $status,
						'payment_method' => $intent_payment_method_id ?? $payment_method_id,
					];
					$result->payment_method = (object) [
						'id'              => $payment_method_id,
						'billing_details' => (object) [ 'email' => 'new@example.com' ],
					];
					return $token;
				}
			);
		} else {
			$this->gateway->method( 'create_token_from_setup_intent' )->willReturnCallback(
				static function ( $intent_id, $user ) use ( $token ) {
					return $token;
				}
			);
		}
		$controller = $this->getMockBuilder( WC_Stripe_Intent_Controller::class )
			->disableOriginalConstructor()->onlyMethods( [ 'get_upe_gateway' ] )->getMock();
		$controller->method( 'get_upe_gateway' )->willReturn( $this->gateway );
		$api_calls     = 0;
		$mock_response = function ( $preempt, $args, $url ) use ( $status, $payment_method_id, $response_source, &$api_calls ) {
			$this->assertStringContainsString( 'setup_intents/seti_current?expand[]=payment_method', $url );
			++$api_calls;
			if ( 'failed_fallback' === $response_source ) {
				return new WP_Error( 'http_request_failed', 'Request timed out' );
			}
			return [
				'response' => [ 'code' => 200 ],
				'body'     => wp_json_encode(
					[
						'status'         => $status,
						'payment_method' => [
							'id'              => $payment_method_id,
							'billing_details' => [ 'email' => 'new@example.com' ],
						],
					]
				),
			];
		};
		add_filter( 'pre_http_request', $mock_response, 10, 3 );
		if ( ! $owner ) {
			wp_set_current_user( $this->factory->user->create( [ 'role' => 'customer' ] ) );
		}
		$_POST['order_id']       = $this->subscription->get_id();
		$_POST['intent_id']      = 'seti_current';
		$_REQUEST['_ajax_nonce'] = $valid_nonce ? wp_create_nonce( 'wc_stripe_update_order_status_nonce' ) : 'invalid';
		Ajax_Test_Helper::init_hooks();
		try {
			ob_start();
			$controller->confirm_change_payment_from_setup_intent_ajax();
			$response = json_decode( ob_get_clean(), true );
		} finally {
			remove_filter( 'pre_http_request', $mock_response, 10 );
		}
		$this->assertSame( $owner && $valid_nonce, $response['success'] );
		$this->assertSame( $owner && $valid_nonce && 'seti_current' === $marker && 'token' !== $response_source ? 1 : 0, $api_calls );
		$this->assertSame( 'failed_fallback' === $response_source ? 1 : 0, wc_notice_count( 'notice' ) );
		$subscription = new WC_Subscription( $this->subscription->get_id() );
		$this->assertSame( $expected_update ? 'new@example.com' : 'old@example.com', $subscription->get_billing_email() );
		$this->assertSame( $this->customer_billing, ( new WC_Customer( $this->customer_id ) )->get_billing() );
		$this->assertSame( $expected_update ? '' : $marker, $subscription->get_meta( '_wc_stripe_billing_update_intent' ) );
	}

	public function provide_confirmations(): array {
		return [
			'success'                         => [ 'seti_current', 'succeeded', 'pm_new', true, true, true ],
			'failed authentication'           => [ 'seti_current', 'requires_payment_method', 'pm_new', true, true, false ],
			'cancelled authentication'        => [ 'seti_current', 'canceled', 'pm_new', true, true, false ],
			'pending authentication'          => [ 'seti_current', 'requires_action', 'pm_new', true, true, false ],
			'different intent'                => [ 'seti_other', 'succeeded', 'pm_new', true, true, false ],
			'different payment method'        => [ 'seti_current', 'succeeded', 'pm_other', true, true, false ],
			'saved card or repeated callback' => [ '', 'succeeded', 'pm_new', true, true, false ],
			'non owner'                       => [ 'seti_current', 'succeeded', 'pm_new', false, true, false ],
			'invalid nonce'                   => [ 'seti_current', 'succeeded', 'pm_new', true, false, false ],
			'generated SEPA payment method'   => [ 'seti_current', 'succeeded', 'pm_new', true, true, false, 'token', 'pm_redirect' ],
			'override without response data'  => [ 'seti_current', 'succeeded', 'pm_new', true, true, true, 'fallback' ],
			'override lookup fails'           => [ 'seti_current', 'succeeded', 'pm_new', true, true, false, 'failed_fallback' ],
			'override with a saved card'      => [ '', 'succeeded', 'pm_new', true, true, false, 'fallback' ],
		];
	}
}
