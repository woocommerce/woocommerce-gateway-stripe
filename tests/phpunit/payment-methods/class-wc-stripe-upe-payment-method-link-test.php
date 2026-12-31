<?php

/**
 * These tests make assertions against class WC_Stripe_UPE_Payment_Method_Link.
 */
class WC_Stripe_UPE_Payment_Method_Link_Test extends WC_Stripe_UPE_Payment_Method_Test_Case {
	/**
	 * Test that `should_show_save_option` always returns false.
	 *
	 * Link handles its own save consent via the Payment Element, so
	 * the store-level save checkbox is never needed.
	 *
	 * @param string $saved_cards The 'saved_cards' setting value.
	 * @return void
	 *
	 * @dataProvider provide_test_should_show_save_option
	 */
	public function test_should_show_save_option( $saved_cards ) {
		$settings             = WC_Stripe_Helper::get_stripe_settings();
		$original_saved_cards = $settings['saved_cards'] ?? '';
		try {
			$settings['saved_cards'] = $saved_cards;
			WC_Stripe_Helper::update_main_stripe_settings( $settings );

			$payment_method = new WC_Stripe_UPE_Payment_Method_Link();

			$this->assertFalse(
				$payment_method->should_show_save_option(),
				'Link should never show the save option regardless of saved_cards setting.'
			);
		} finally {
			$settings['saved_cards'] = $original_saved_cards;
			WC_Stripe_Helper::update_main_stripe_settings( $settings );
		}
	}

	/**
	 * Data provider for `test_should_show_save_option`.
	 *
	 * @return array
	 */
	public function provide_test_should_show_save_option() {
		return [
			'saved cards enabled'  => [ 'saved_cards' => 'yes' ],
			'saved cards disabled' => [ 'saved_cards' => 'no' ],
		];
	}

	/**
	 * Test that {@see WC_Stripe_UPE_Payment_Method_Link::is_available_for_account_country()}
	 * behaves as expected.
	 *
	 * @param string $account_country The account country.
	 * @param bool   $expected_result The expected result.
	 * @return void
	 *
	 * @dataProvider provide_test_is_available_for_account_country
	 */
	public function test_is_available_for_account_country( string $account_country, bool $expected_result ): void {
		$this->run_is_available_for_account_country_test( WC_Stripe_UPE_Payment_Method_Link::class, $account_country, $expected_result );
	}

	/**
	 * Data provider for {@see test_is_available_for_account_country()}.
	 *
	 * @return array
	 */
	public function provide_test_is_available_for_account_country(): array {
		return [
			'US is supported'     => [ WC_Stripe_Country_Code::UNITED_STATES, true ],
			'GB is supported'     => [ WC_Stripe_Country_Code::UNITED_KINGDOM, true ],
			'ES is supported'     => [ WC_Stripe_Country_Code::SPAIN, true ],
			'JP is supported'     => [ WC_Stripe_Country_Code::JAPAN, true ],
			'BR is not supported' => [ WC_Stripe_Country_Code::BRAZIL, false ],
			'TH is not supported' => [ WC_Stripe_Country_Code::THAILAND, false ],
			'ZZ is supported'     => [ 'ZZ', true ],
		];
	}

	/**
	 * Test that `filter_gateway_title` does not look up an order when the global post is not an order.
	 *
	 * @param string $id The gateway ID.
	 * @return void
	 * @dataProvider provide_gateway_ids
	 */
	public function test_filter_gateway_title_skips_order_lookup_outside_orders( string $id ): void {
		$original_theorder   = $GLOBALS['theorder'] ?? null;
		$original_post       = $GLOBALS['post'] ?? null;
		$GLOBALS['theorder'] = null;
		$GLOBALS['post']     = self::factory()->post->create_and_get( [ 'post_type' => 'page' ] ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Simulates viewing a page.

		$order_queries = [];
		$log_queries   = function ( $query ) use ( &$order_queries ) {
			if ( false !== strpos( $query, 'wc_orders' ) ) {
				$order_queries[] = $query;
			}
			return $query;
		};
		$enable_hpos   = function () {
			return 'yes';
		};
		add_filter( 'pre_option_woocommerce_custom_orders_table_enabled', $enable_hpos );
		add_filter( 'query', $log_queries );

		try {
			$actual   = ( new WC_Stripe_UPE_Payment_Method_Link() )->filter_gateway_title( 'Credit / Debit Card', $id );
			$theorder = $GLOBALS['theorder'];
		} finally {
			remove_filter( 'query', $log_queries );
			remove_filter( 'pre_option_woocommerce_custom_orders_table_enabled', $enable_hpos );
			$GLOBALS['theorder'] = $original_theorder;
			$GLOBALS['post']     = $original_post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restores the global set above.
		}

		$this->assertSame( 'Credit / Debit Card', $actual );
		$this->assertSame( [], $order_queries );
		$this->assertNull( $theorder );
	}

	/**
	 * Provider for `test_filter_gateway_title_skips_order_lookup_outside_orders`.
	 *
	 * @return array
	 */
	public function provide_gateway_ids(): array {
		return [
			'Stripe gateway' => [ 'stripe' ],
			'other gateway'  => [ 'cod' ],
		];
	}

	/**
	 * Test that `filter_gateway_title` uses the order from the global post when orders are stored as posts.
	 *
	 * @return void
	 */
	public function test_filter_gateway_title_uses_order_from_global_post(): void {
		$original_theorder = $GLOBALS['theorder'] ?? null;
		$original_post     = $GLOBALS['post'] ?? null;
		$disable_hpos      = function () {
			return 'no';
		};
		add_filter( 'pre_option_woocommerce_custom_orders_table_enabled', $disable_hpos );

		try {
			$order = WC_Helper_Order::create_order();
			$order->set_payment_method_title( WC_Stripe_Payment_Methods::LINK_LABEL );
			$order->save();

			$GLOBALS['theorder'] = null;
			$GLOBALS['post']     = get_post( $order->get_id() ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Simulates the order edit screen.

			$stripe_title = ( new WC_Stripe_UPE_Payment_Method_Link() )->filter_gateway_title( 'Credit / Debit Card', 'stripe' );
			$other_title  = ( new WC_Stripe_UPE_Payment_Method_Link() )->filter_gateway_title( 'Cash on delivery', 'cod' );
		} finally {
			remove_filter( 'pre_option_woocommerce_custom_orders_table_enabled', $disable_hpos );
			$GLOBALS['theorder'] = $original_theorder;
			$GLOBALS['post']     = $original_post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restores the global set above.
		}

		$this->assertSame( WC_Stripe_Payment_Methods::LINK_LABEL, $stripe_title );
		$this->assertSame( 'Cash on delivery', $other_title );
	}
}
