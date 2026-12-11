<?php

/**
 * Class WC_Stripe_Order_Fraud_And_Risk_Helper tests.
 */
class WC_Stripe_Order_Fraud_And_Risk_Helper_Test extends WP_UnitTestCase {
	/**
	 * The Stripe HTTP mock installed by the test.
	 *
	 * @var callable|null
	 */
	private $stripe_request_mock;

	public function test_get_order_transaction_fraud_flags_ignores_flags_for_previous_charge(): void {
		$order = WC_Helper_Order::create_order();
		$order->set_transaction_id( 'ch_current_charge' );
		$order->update_meta_data(
			WC_Stripe_Order_Fraud_And_Risk_Helper::STRIPE_CHARGE_FRAUD_FLAGS_META_NAME,
			wp_json_encode(
				[
					'charge_id'     => 'ch_previous_charge',
					'fraud_details' => [ 'stripe_report' => 'fraudulent' ],
				]
			)
		);
		$order->save();

		$this->assertNull( WC_Stripe_Order_Fraud_And_Risk_Helper::get_order_transaction_fraud_and_risk_flags( $order ) );
	}

	public function test_get_order_transaction_fraud_flags_keeps_flags_without_transaction_id(): void {
		$order = WC_Helper_Order::create_order();
		$order->update_meta_data(
			WC_Stripe_Order_Fraud_And_Risk_Helper::STRIPE_CHARGE_FRAUD_FLAGS_META_NAME,
			wp_json_encode(
				[
					'charge_id'     => 'ch_failed_charge',
					'fraud_details' => [ 'stripe_report' => 'fraudulent' ],
				]
			)
		);
		$order->save();

		$flags = WC_Stripe_Order_Fraud_And_Risk_Helper::get_order_transaction_fraud_and_risk_flags( $order );
		$this->assertSame( 'ch_failed_charge', $flags->charge_id );
		$this->assertSame( 'fraudulent', $flags->fraud_details->stripe_report );
	}

	public function test_refresh_order_fraud_and_risk_flags_fetches_linked_charge(): void {
		$charge_id = 'ch_test_fraud_refresh';
		$order     = WC_Helper_Order::create_order();
		$order->set_transaction_id( $charge_id );
		$order->save();

		$this->assertNull( WC_Stripe_Order_Fraud_And_Risk_Helper::get_order_transaction_fraud_and_risk_flags( $order ) );

		$request                   = 'GET ' . WC_Stripe_API::ENDPOINT . 'charges/' . rawurlencode( $charge_id );
		$requests                  = [];
		$this->stripe_request_mock = static function ( $preempt, $request_args, $url ) use ( &$requests, $request, $charge_id ) {
			$actual_request = ( $request_args['method'] ?? '' ) . ' ' . $url;
			$requests[]     = $actual_request;

			if ( $request !== $actual_request ) {
				return new WP_Error( 'unexpected_request', $actual_request );
			}

			return [
				'response' => [
					'code'    => 200,
					'message' => '',
				],
				'body'     => wp_json_encode(
					[
						'id'            => $charge_id,
						'object'        => 'charge',
						'fraud_details' => [ 'stripe_report' => 'fraudulent' ],
						'outcome'       => [ 'risk_level' => 'highest' ],
					]
				),
			];
		};
		add_filter( 'pre_http_request', $this->stripe_request_mock, 10, 3 );

		try {
			$this->assertTrue( WC_Stripe_Order_Fraud_And_Risk_Helper::refresh_order_fraud_and_risk_flags( $order ) );
		} finally {
			remove_filter( 'pre_http_request', $this->stripe_request_mock );
		}

		$this->assertSame( [ $request ], $requests );
		$flags = WC_Stripe_Order_Fraud_And_Risk_Helper::get_order_transaction_fraud_and_risk_flags( wc_get_order( $order->get_id() ) );
		$this->assertSame( $charge_id, $flags->charge_id );
		$this->assertSame( 'fraudulent', $flags->fraud_details->stripe_report );
		$this->assertSame( 'highest', $flags->outcome->risk_level );
	}
}
