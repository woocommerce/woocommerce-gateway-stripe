<?php

require_once __DIR__ . '/../helpers/wcs-early-renewal-functions.php';

/**
 * Tests for the WC_Stripe_Email_Failed_Authentication_Retry class.
 */
class WC_Stripe_Email_Failed_Authentication_Retry_Test extends WP_UnitTestCase {
	/**
	 * @inheritDoc
	 */
	public function tear_down() {
		WCS_Retry_Manager::mock_reset();

		parent::tear_down();
	}

	/**
	 * The order object is optional, so the email must resolve it from the ID, and must not
	 * be sent when there is no such order.
	 *
	 * @dataProvider provide_trigger_orders
	 *
	 * @param bool $order_exists   Whether the order ID belongs to an order.
	 * @param bool $pass_order     Whether to pass the order object as well as its ID.
	 * @param int  $expected_count The expected number of emails.
	 * @return void
	 */
	public function test_trigger_resolves_order( bool $order_exists, bool $pass_order, int $expected_count ) {
		$order = WC_Helper_Order::create_order();

		WCS_Retry_Manager::$mock_last_retry = new WCS_Retry();

		$subjects = [];
		add_filter(
			'pre_wp_mail',
			function ( $result, $atts ) use ( &$subjects ) {
				$subjects[] = $atts['subject'];
				return true;
			},
			10,
			2
		);

		$email            = new WC_Stripe_Email_Failed_Authentication_Retry();
		$email->recipient = 'admin@example.com';
		$email->trigger( $order_exists ? $order->get_id() : PHP_INT_MAX, $pass_order ? $order : null );

		$this->assertCount( $expected_count, $subjects );
		if ( $expected_count ) {
			$this->assertStringContainsString( (string) $order->get_order_number(), $subjects[0] );
		}
	}

	/**
	 * Provider for {@see test_trigger_resolves_order()}.
	 *
	 * @return array
	 */
	public function provide_trigger_orders(): array {
		return [
			'order object passed'        => [ true, true, 1 ],
			'only a valid order ID'      => [ true, false, 1 ],
			'order ID that has no order' => [ false, false, 0 ],
		];
	}
}
