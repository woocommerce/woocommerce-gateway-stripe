<?php

/**
 * These tests make assertions against class WC_Stripe_Woo_Compat_Utils.
 */
class WC_Stripe_Woo_Compat_Utils_Test extends WP_UnitTestCase {
	/**
	 * The original value of the global order.
	 *
	 * @var mixed
	 */
	private $original_theorder;

	/**
	 * The original value of the global post.
	 *
	 * @var mixed
	 */
	private $original_post;

	/**
	 * Setup test.
	 *
	 * @return void
	 */
	public function set_up() {
		parent::set_up();

		$this->original_theorder = $GLOBALS['theorder'] ?? null;
		$this->original_post     = $GLOBALS['post'] ?? null;
		$GLOBALS['theorder']     = null;
		$GLOBALS['post']         = null;

		// Store orders as posts, so that the global post can be an order.
		add_filter( 'pre_option_woocommerce_custom_orders_table_enabled', [ $this, 'return_no' ] );
	}

	/**
	 * Teardown test.
	 *
	 * @return void
	 */
	public function tear_down() {
		remove_filter( 'pre_option_woocommerce_custom_orders_table_enabled', [ $this, 'return_no' ] );

		$GLOBALS['theorder'] = $this->original_theorder;
		$GLOBALS['post']     = $this->original_post;

		parent::tear_down();
	}

	/**
	 * Returns "no". Used to force an option value.
	 *
	 * @return string
	 */
	public function return_no(): string {
		return 'no';
	}

	/**
	 * Test that `get_current_order` prefers the global order over the global post.
	 *
	 * @return void
	 */
	public function test_get_current_order_returns_the_global_order(): void {
		$order      = WC_Helper_Order::create_order();
		$post_order = WC_Helper_Order::create_order();

		$GLOBALS['theorder'] = $order;
		$GLOBALS['post']     = get_post( $post_order->get_id() );

		$this->assertSame( $order, WC_Stripe_Woo_Compat_Utils::get_current_order() );
	}

	/**
	 * Test that `get_current_order` loads the order from the global post, without setting the global order.
	 *
	 * @return void
	 */
	public function test_get_current_order_loads_the_order_from_the_global_post(): void {
		$order = WC_Helper_Order::create_order();

		$GLOBALS['post'] = get_post( $order->get_id() );

		$actual = WC_Stripe_Woo_Compat_Utils::get_current_order();

		$this->assertInstanceOf( WC_Order::class, $actual );
		$this->assertSame( $order->get_id(), $actual->get_id() );
		$this->assertNull( $GLOBALS['theorder'] );
	}

	/**
	 * Test that `get_current_order` returns null when the globals do not hold an order.
	 *
	 * @param string $global_post The kind of global post to set up.
	 * @return void
	 * @dataProvider provide_test_get_current_order_returns_null
	 */
	public function test_get_current_order_returns_null( string $global_post ): void {
		switch ( $global_post ) {
			case 'page':
				$GLOBALS['post'] = self::factory()->post->create_and_get( [ 'post_type' => 'page' ] );
				break;
			case 'refund':
				$order           = WC_Helper_Order::create_order();
				$refund          = wc_create_refund(
					[
						'order_id' => $order->get_id(),
						'amount'   => 1,
					]
				);
				$GLOBALS['post'] = get_post( $refund->get_id() );
				break;
			case 'not a post':
				$GLOBALS['post'] = (object) [ 'ID' => WC_Helper_Order::create_order()->get_id() ];
				break;
		}

		$this->assertNull( WC_Stripe_Woo_Compat_Utils::get_current_order() );
	}

	/**
	 * Provider for `test_get_current_order_returns_null`.
	 *
	 * @return array
	 */
	public function provide_test_get_current_order_returns_null(): array {
		return [
			'no global post'               => [ 'none' ],
			'global post is a page'        => [ 'page' ],
			'global post is a refund'      => [ 'refund' ],
			'global post is not a WP_Post' => [ 'not a post' ],
		];
	}
}
