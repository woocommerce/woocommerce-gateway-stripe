<?php

use Automattic\WooCommerce\Enums\OrderStatus;

/**
 * Tests for WC_Stripe_Radar_Blocked_Renewals.
 */
class WC_Stripe_Radar_Blocked_Renewals_Test extends WP_UnitTestCase {

	private const RADAR_NOTE = 'Stripe Radar blocked payment for the saved payment method (reason: previously_declined_do_not_retry). The automatic retry has been cancelled to prevent further blocked payment attempts.';

	/**
	 * Order types registered before the test.
	 *
	 * @var array
	 */
	private $original_order_types;

	/**
	 * Original HPOS setting.
	 *
	 * @var string
	 */
	private $original_hpos_setting;

	/**
	 * Original HPOS sync setting.
	 *
	 * @var string
	 */
	private $original_sync_setting;

	public function set_up(): void {
		global $wc_order_types;

		parent::set_up();

		$this->original_order_types  = $wc_order_types;
		$this->original_hpos_setting = get_option( 'woocommerce_custom_orders_table_enabled', 'no' );
		$this->original_sync_setting = get_option( 'woocommerce_custom_orders_table_data_sync_enabled', 'no' );
		add_filter( 'wc_allow_changing_orders_storage_while_sync_is_pending', '__return_true' );
		wc_register_order_type( 'shop_subscription', [ 'class_name' => 'WC_Subscription' ] );

		WCS_Retry_Manager::mock_reset();
		WC_Subscriptions_Helpers::$wcs_get_subscriptions_for_renewal_order = null;
		delete_option( 'wc_stripe_radar_blocked_renewals_notice_dismissed' );
		delete_option( 'wc_stripe_radar_blocked_renewals_scan_complete' );
	}

	public function tear_down(): void {
		global $wc_order_types;

		unset( $_GET[ WC_Stripe_Radar_Blocked_Renewals::LIST_TABLE_QUERY_VAR ] );
		WCS_Retry_Manager::mock_reset();
		WC_Subscriptions_Helpers::$wcs_get_subscriptions_for_renewal_order = null;
		delete_option( 'wc_stripe_radar_blocked_renewals_notice_dismissed' );
		delete_option( 'wc_stripe_radar_blocked_renewals_scan_complete' );

		unregister_post_type( 'shop_subscription' );
		$wc_order_types = $this->original_order_types;
		update_option( 'woocommerce_custom_orders_table_enabled', $this->original_hpos_setting );
		update_option( 'woocommerce_custom_orders_table_data_sync_enabled', $this->original_sync_setting );
		remove_filter( 'wc_allow_changing_orders_storage_while_sync_is_pending', '__return_true' );

		parent::tear_down();
	}

	/**
	 * @dataProvider detection_provider
	 *
	 * @param string      $subscription_status The subscription status.
	 * @param string      $payment_method      The subscription payment method.
	 * @param string|null $renewal_status      The latest renewal order status, or null for no renewal order.
	 * @param string|null $retry_status        The status of the order's last retry, or null for none.
	 * @param string[]    $notes               Renewal order notes, oldest first.
	 * @param bool        $expected            Whether the subscription is affected.
	 */
	public function test_get_renewal_order_without_payment_link( string $subscription_status, string $payment_method, ?string $renewal_status, ?string $retry_status, array $notes, bool $expected ): void {
		$renewal_order = null !== $renewal_status ? $this->create_renewal_order( $renewal_status, $notes ) : null;
		$subscription  = $this->create_subscription( $subscription_status, $payment_method, $renewal_order );
		if ( null !== $retry_status ) {
			WCS_Retry_Manager::$mock_last_retry = new WCS_Retry( $retry_status );
		}

		$result = ( new WC_Stripe_Radar_Blocked_Renewals() )->get_renewal_order_without_payment_link( $subscription );

		if ( $expected ) {
			$this->assertInstanceOf( WC_Order::class, $result );
			$this->assertSame( $renewal_order->get_id(), $result->get_id() );
		} else {
			$this->assertNull( $result );
		}
	}

	public function detection_provider(): array {
		$failure = 'The card was declined.';

		return [
			'failed renewal blocked by Radar'               => [ 'on-hold', 'stripe', OrderStatus::FAILED, null, [ $failure, self::RADAR_NOTE ], true ],
			'pending renewal blocked by Radar'              => [ 'on-hold', 'stripe', OrderStatus::PENDING, null, [ self::RADAR_NOTE ], true ],
			'non-card Stripe payment method'                => [ 'on-hold', 'stripe_sepa_debit', OrderStatus::FAILED, null, [ self::RADAR_NOTE ], true ],
			'retry already cancelled'                       => [ 'on-hold', 'stripe', OrderStatus::FAILED, 'cancelled', [ self::RADAR_NOTE ], true ],
			'subscription not on hold'                      => [ 'active', 'stripe', OrderStatus::FAILED, null, [ self::RADAR_NOTE ], false ],
			'other gateway'                                 => [ 'on-hold', 'ppcp-gateway', OrderStatus::FAILED, null, [ self::RADAR_NOTE ], false ],
			'no renewal order'                              => [ 'on-hold', 'stripe', null, null, [], false ],
			'renewal order paid'                            => [ 'on-hold', 'stripe', OrderStatus::PROCESSING, null, [ self::RADAR_NOTE ], false ],
			'retry pending'                                 => [ 'on-hold', 'stripe', OrderStatus::PENDING, 'pending', [ self::RADAR_NOTE ], false ],
			'retry processing'                              => [ 'on-hold', 'stripe', OrderStatus::PENDING, 'processing', [ self::RADAR_NOTE ], false ],
			'ordinary decline'                              => [ 'on-hold', 'stripe', OrderStatus::FAILED, null, [ $failure ], false ],
			'Radar block after the fix, no retry scheduled' => [ 'on-hold', 'stripe', OrderStatus::FAILED, null, [ 'Stripe Radar blocked payment for the saved payment method as high risk. No automatic retry was scheduled, to prevent further blocked payment attempts.' ], false ],
			'renewal invoice sent before the block'         => [ 'on-hold', 'stripe', OrderStatus::FAILED, null, [ 'Email "Customer Renewal Invoice" sent.', self::RADAR_NOTE ], false ],
			'order details email sent after the block'      => [ 'on-hold', 'stripe', OrderStatus::FAILED, null, [ self::RADAR_NOTE, 'Email "Order details" sent.' ], false ],
			'payment request email sent after the block'    => [ 'on-hold', 'stripe', OrderStatus::FAILED, null, [ self::RADAR_NOTE, 'Email "Payment request" sent.' ], false ],
			'order details sent manually before WC 10.9'    => [ 'on-hold', 'stripe', OrderStatus::FAILED, null, [ self::RADAR_NOTE, 'Order details manually sent to customer.' ], false ],
			'order details sent through the REST API'       => [ 'on-hold', 'stripe', OrderStatus::FAILED, null, [ self::RADAR_NOTE, 'Order details sent to customer@example.com.' ], false ],
			'only the retry emails sent'                    => [ 'on-hold', 'stripe', OrderStatus::FAILED, null, [ 'Email "Customer Payment Retry" sent.', 'Email "Payment Retry" sent.', self::RADAR_NOTE ], true ],
		];
	}

	public function test_detects_note_saved_in_site_language(): void {
		$translated_suffix = 'De automatische nieuwe poging is geannuleerd.';
		$translate         = static function ( $translation, $text, $domain ) use ( $translated_suffix ) {
			if ( 'woocommerce-gateway-stripe' === $domain && 'The automatic retry has been cancelled to prevent further blocked payment attempts.' === $text ) {
				return $translated_suffix;
			}
			return $translation;
		};
		add_filter( 'gettext', $translate, 10, 3 );

		try {
			$renewal_order = $this->create_renewal_order( OrderStatus::FAILED, [ 'Stripe Radar heeft de betaling geblokkeerd. ' . $translated_suffix ] );
			$subscription  = $this->create_subscription( 'on-hold', 'stripe', $renewal_order );

			$this->assertNotNull( ( new WC_Stripe_Radar_Blocked_Renewals() )->get_renewal_order_without_payment_link( $subscription ) );
		} finally {
			remove_filter( 'gettext', $translate, 10 );
		}
	}

	public function test_maybe_flag_subscription_saves_renewal_order_id(): void {
		$renewal_order = $this->create_renewal_order( OrderStatus::FAILED, [ self::RADAR_NOTE ] );
		$subscription  = $this->create_subscription( 'on-hold', 'stripe', $renewal_order );

		$this->assertTrue( ( new WC_Stripe_Radar_Blocked_Renewals() )->maybe_flag_subscription( $subscription ) );
		$this->assertSame( $renewal_order->get_id(), absint( wc_get_order( $subscription->get_id() )->get_meta( WC_Stripe_Radar_Blocked_Renewals::RENEWAL_ORDER_META_KEY ) ) );
	}

	public function test_maybe_flag_subscription_leaves_unaffected_subscription_alone(): void {
		$renewal_order = $this->create_renewal_order( OrderStatus::FAILED, [ 'The card was declined.' ] );
		$subscription  = $this->create_subscription( 'on-hold', 'stripe', $renewal_order );

		$this->assertFalse( ( new WC_Stripe_Radar_Blocked_Renewals() )->maybe_flag_subscription( $subscription ) );
		$this->assertSame( '', wc_get_order( $subscription->get_id() )->get_meta( WC_Stripe_Radar_Blocked_Renewals::RENEWAL_ORDER_META_KEY ) );
	}

	/**
	 * @dataProvider payment_link_email_provider
	 *
	 * @param bool   $sent             Whether the email was sent.
	 * @param string $email_id         The email ID.
	 * @param bool   $for_flagged      Whether the email is for the flagged renewal order.
	 * @param bool   $expected_cleared Whether the flag is cleared.
	 */
	public function test_clear_flag_after_payment_link_email( bool $sent, string $email_id, bool $for_flagged, bool $expected_cleared ): void {
		$renewal_order = $this->create_renewal_order( OrderStatus::FAILED, [ self::RADAR_NOTE ] );
		$subscription  = $this->create_subscription( 'on-hold', 'stripe', $renewal_order );
		$subscription->update_meta_data( WC_Stripe_Radar_Blocked_Renewals::RENEWAL_ORDER_META_KEY, $renewal_order->get_id() );
		$subscription->save_meta_data();
		WC_Subscriptions_Helpers::$wcs_get_subscriptions_for_renewal_order = [ $subscription ];

		$email         = new stdClass();
		$email->object = $for_flagged ? $renewal_order : $this->create_renewal_order( OrderStatus::FAILED, [] );

		( new WC_Stripe_Radar_Blocked_Renewals() )->clear_flag_after_payment_link_email( $sent, $email_id, $email );

		$flag = wc_get_order( $subscription->get_id() )->get_meta( WC_Stripe_Radar_Blocked_Renewals::RENEWAL_ORDER_META_KEY );
		$this->assertSame( $expected_cleared, '' === $flag );
	}

	public function payment_link_email_provider(): array {
		return [
			'order details email'          => [ true, 'customer_invoice', true, true ],
			'customer renewal invoice'     => [ true, 'customer_renewal_invoice', true, true ],
			'email failed to send'         => [ false, 'customer_invoice', true, false ],
			'email without a payment link' => [ true, 'customer_payment_retry', true, false ],
			'email for another order'      => [ true, 'customer_invoice', false, false ],
		];
	}

	/**
	 * @dataProvider status_change_provider
	 *
	 * @param string $new_status       The new subscription status.
	 * @param bool   $expected_cleared Whether the flag is cleared.
	 */
	public function test_clear_flag_when_no_longer_on_hold( string $new_status, bool $expected_cleared ): void {
		$subscription = $this->create_subscription( 'on-hold', 'stripe', null );
		$subscription->update_meta_data( WC_Stripe_Radar_Blocked_Renewals::RENEWAL_ORDER_META_KEY, 123 );
		$subscription->save_meta_data();

		( new WC_Stripe_Radar_Blocked_Renewals() )->clear_flag_when_no_longer_on_hold( $subscription, $new_status );

		$flag = wc_get_order( $subscription->get_id() )->get_meta( WC_Stripe_Radar_Blocked_Renewals::RENEWAL_ORDER_META_KEY );
		$this->assertSame( $expected_cleared, '' === $flag );
	}

	public function status_change_provider(): array {
		return [
			'reactivated'   => [ 'active', true ],
			'cancelled'     => [ 'cancelled', true ],
			'still on hold' => [ 'on-hold', false ],
		];
	}

	public function test_list_table_query_args_are_limited_to_flagged_subscriptions(): void {
		$_GET[ WC_Stripe_Radar_Blocked_Renewals::LIST_TABLE_QUERY_VAR ] = '1';

		$existing_clause = [
			'key'   => '_requires_manual_renewal',
			'value' => 'true',
		];
		$query_args      = ( new WC_Stripe_Radar_Blocked_Renewals() )->filter_list_table_query_args(
			[
				'type'       => 'shop_subscription',
				'status'     => [ 'wc-active', 'wc-on-hold' ],
				'meta_query' => [ $existing_clause ], // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
			]
		);

		$this->assertSame( [ 'wc-on-hold' ], $query_args['status'] );
		$this->assertSame(
			[
				$existing_clause,
				[
					'key'     => WC_Stripe_Radar_Blocked_Renewals::RENEWAL_ORDER_META_KEY,
					'compare' => 'EXISTS',
				],
			],
			$query_args['meta_query']
		);
	}

	public function test_list_table_query_args_are_unchanged_without_query_var(): void {
		$query_args = [
			'type'   => 'shop_subscription',
			'status' => [ 'wc-active' ],
		];

		$this->assertSame( $query_args, ( new WC_Stripe_Radar_Blocked_Renewals() )->filter_list_table_query_args( $query_args ) );
	}

	/**
	 * @dataProvider legacy_request_provider
	 *
	 * @param string $post_type    The list table post type.
	 * @param bool   $with_var     Whether the query var is present.
	 * @param bool   $expect_limit Whether the request is limited to flagged subscriptions.
	 */
	public function test_legacy_list_table_request( string $post_type, bool $with_var, bool $expect_limit ): void {
		global $typenow;

		$original_typenow = $typenow;
		$original_screen  = $GLOBALS['current_screen'] ?? null;
		set_current_screen( 'edit-' . $post_type );
		$typenow = $post_type; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		if ( $with_var ) {
			$_GET[ WC_Stripe_Radar_Blocked_Renewals::LIST_TABLE_QUERY_VAR ] = '1';
		}

		try {
			$query_vars = ( new WC_Stripe_Radar_Blocked_Renewals() )->filter_legacy_list_table_request( [ 'post_type' => $post_type ] );
		} finally {
			$typenow                   = $original_typenow; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			$GLOBALS['current_screen'] = $original_screen;
		}

		if ( $expect_limit ) {
			$this->assertSame( 'wc-on-hold', $query_vars['post_status'] );
			$this->assertSame( WC_Stripe_Radar_Blocked_Renewals::RENEWAL_ORDER_META_KEY, $query_vars['meta_query'][0]['key'] );
		} else {
			$this->assertSame( [ 'post_type' => $post_type ], $query_vars );
		}
	}

	public function legacy_request_provider(): array {
		return [
			'subscriptions list with query var'    => [ 'shop_subscription', true, true ],
			'subscriptions list without query var' => [ 'shop_subscription', false, false ],
			'orders list with query var'           => [ 'shop_order', true, false ],
		];
	}

	/**
	 * @dataProvider storage_provider
	 *
	 * @param bool $use_hpos Whether HPOS is authoritative.
	 */
	public function test_count_subscriptions_for_notice_counts_flagged_subscriptions_on_hold( bool $use_hpos ): void {
		$this->configure_storage( $use_hpos );
		update_option( 'wc_stripe_radar_blocked_renewals_scan_complete', 'yes' );

		$this->create_stored_subscription( 'wc-on-hold', true );
		$this->create_stored_subscription( 'wc-on-hold', true );
		$this->create_stored_subscription( 'wc-on-hold', false );
		$this->create_stored_subscription( 'wc-active', true );

		$this->assertSame( 2, WC_Stripe_Radar_Blocked_Renewals::count_subscriptions_for_notice() );
		$this->assertFalse( get_option( 'wc_stripe_radar_blocked_renewals_notice_dismissed' ) );
	}

	public function storage_provider(): array {
		return [
			'HPOS'          => [ true ],
			'posts storage' => [ false ],
		];
	}

	public function test_count_subscriptions_for_notice_is_zero_until_scan_completes(): void {
		$this->create_stored_subscription( 'wc-on-hold', true );

		$this->assertSame( 0, WC_Stripe_Radar_Blocked_Renewals::count_subscriptions_for_notice() );
	}

	public function test_count_subscriptions_for_notice_is_zero_after_dismissal(): void {
		update_option( 'wc_stripe_radar_blocked_renewals_scan_complete', 'yes' );
		$this->create_stored_subscription( 'wc-on-hold', true );
		WC_Stripe_Radar_Blocked_Renewals::dismiss_notice();

		$this->assertSame( 0, WC_Stripe_Radar_Blocked_Renewals::count_subscriptions_for_notice() );
	}

	public function test_count_subscriptions_for_notice_stops_once_none_are_left(): void {
		update_option( 'wc_stripe_radar_blocked_renewals_scan_complete', 'yes' );

		$this->assertSame( 0, WC_Stripe_Radar_Blocked_Renewals::count_subscriptions_for_notice() );
		$this->assertSame( 'yes', get_option( 'wc_stripe_radar_blocked_renewals_notice_dismissed' ) );
	}

	/**
	 * @dataProvider storage_provider
	 *
	 * @param bool $use_hpos Whether HPOS is authoritative.
	 */
	public function test_get_list_table_url( bool $use_hpos ): void {
		$this->configure_storage( $use_hpos );

		$expected = $use_hpos
			? admin_url( 'admin.php?page=wc-orders--shop_subscription&wc_stripe_radar_blocked_renewals=1' )
			: admin_url( 'edit.php?post_type=shop_subscription&wc_stripe_radar_blocked_renewals=1' );

		$this->assertSame( $expected, WC_Stripe_Radar_Blocked_Renewals::get_list_table_url() );
	}

	/**
	 * Creates a renewal order with the given status and notes.
	 *
	 * @param string   $status The order status.
	 * @param string[] $notes  Notes, oldest first.
	 * @return WC_Order
	 */
	private function create_renewal_order( string $status, array $notes ): WC_Order {
		$order = WC_Helper_Order::create_order();
		$order->set_status( $status );
		$order->save();

		foreach ( $notes as $note ) {
			$order->add_order_note( $note );
		}

		return $order;
	}

	/**
	 * Creates a saved subscription whose status and latest order are seeded on the test double.
	 *
	 * @param string        $status         The subscription status.
	 * @param string        $payment_method The payment method ID.
	 * @param WC_Order|null $renewal_order  The latest renewal order.
	 * @return WC_Subscription
	 */
	private function create_subscription( string $status, string $payment_method, ?WC_Order $renewal_order ): WC_Subscription {
		$subscription = new WC_Subscription();
		$subscription->set_payment_method( $payment_method );
		$subscription->save();
		$subscription->set_status( $status );
		$subscription->set_mock_last_order( $renewal_order );

		return $subscription;
	}

	/**
	 * Creates a subscription with the given stored status, flagged or not.
	 *
	 * The test double keeps its status in memory, so the stored status is written directly.
	 *
	 * @param string $status  The stored status, with the wc- prefix.
	 * @param bool   $flagged Whether the subscription is flagged.
	 * @return void
	 */
	private function create_stored_subscription( string $status, bool $flagged ): void {
		global $wpdb;

		$subscription = new WC_Subscription();
		if ( $flagged ) {
			$subscription->update_meta_data( WC_Stripe_Radar_Blocked_Renewals::RENEWAL_ORDER_META_KEY, 1 );
		}
		$subscription->save();

		if ( WC_Stripe_Woo_Compat_Utils::is_custom_orders_table_enabled() ) {
			$wpdb->update( $wpdb->prefix . 'wc_orders', [ 'status' => $status ], [ 'id' => $subscription->get_id() ] );
		} else {
			$wpdb->update( $wpdb->posts, [ 'post_status' => $status ], [ 'ID' => $subscription->get_id() ] );
		}
	}

	/**
	 * Selects the authoritative order storage.
	 *
	 * @param bool $use_hpos Whether HPOS is authoritative.
	 * @return void
	 */
	private function configure_storage( bool $use_hpos ): void {
		update_option( 'woocommerce_custom_orders_table_data_sync_enabled', 'no' );
		update_option( 'woocommerce_custom_orders_table_enabled', $use_hpos ? 'yes' : 'no' );
	}
}
