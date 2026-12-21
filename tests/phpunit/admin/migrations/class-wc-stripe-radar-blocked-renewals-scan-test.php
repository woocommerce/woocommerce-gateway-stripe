<?php

use Automattic\WooCommerce\Enums\OrderStatus;

/**
 * Tests for WC_Stripe_Radar_Blocked_Renewals_Scan.
 */
class WC_Stripe_Radar_Blocked_Renewals_Scan_Test extends WP_UnitTestCase {

	private const OPTIONS = [
		'wc_stripe_radar_blocked_renewals_scan_started',
		'wc_stripe_radar_blocked_renewals_scan_complete',
		'wc_stripe_radar_blocked_renewals_scan_cursor',
	];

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

	/**
	 * Subscriptions wcs_get_subscription() returns, keyed by ID.
	 *
	 * @var WC_Subscription[]
	 */
	private $subscriptions = [];

	public function set_up(): void {
		global $wc_order_types;

		parent::set_up();

		$this->original_order_types  = $wc_order_types;
		$this->original_hpos_setting = get_option( 'woocommerce_custom_orders_table_enabled', 'no' );
		$this->original_sync_setting = get_option( 'woocommerce_custom_orders_table_data_sync_enabled', 'no' );
		add_filter( 'wc_allow_changing_orders_storage_while_sync_is_pending', '__return_true' );
		wc_register_order_type( 'shop_subscription', [ 'class_name' => 'WC_Subscription' ] );

		$this->subscriptions = [];
		WC_Subscriptions::set_wcs_get_subscription(
			function ( $subscription_id ) {
				return $this->subscriptions[ $subscription_id ] ?? false;
			}
		);
		WCS_Retry_Manager::mock_reset();

		foreach ( self::OPTIONS as $option ) {
			delete_option( $option );
		}
		as_unschedule_all_actions( WC_Stripe_Radar_Blocked_Renewals_Scan::BATCH_HOOK, [], WC_Stripe_Action_Scheduler_Service::GROUP_ID );
	}

	public function tear_down(): void {
		global $wc_order_types;

		as_unschedule_all_actions( WC_Stripe_Radar_Blocked_Renewals_Scan::BATCH_HOOK, [], WC_Stripe_Action_Scheduler_Service::GROUP_ID );
		foreach ( self::OPTIONS as $option ) {
			delete_option( $option );
		}
		WC_Subscriptions::set_wcs_get_subscription( null );
		WCS_Retry_Manager::mock_reset();

		unregister_post_type( 'shop_subscription' );
		$wc_order_types = $this->original_order_types;
		update_option( 'woocommerce_custom_orders_table_enabled', $this->original_hpos_setting );
		update_option( 'woocommerce_custom_orders_table_data_sync_enabled', $this->original_sync_setting );
		remove_filter( 'wc_allow_changing_orders_storage_while_sync_is_pending', '__return_true' );

		parent::tear_down();
	}

	/**
	 * @dataProvider previous_version_provider
	 *
	 * @param string|false $previous_version The version before the upgrade.
	 * @param bool         $expect_scan      Whether a scan is scheduled.
	 */
	public function test_maybe_migrate_schedules_scan_only_after_affected_versions( $previous_version, bool $expect_scan ): void {
		( new WC_Stripe_Radar_Blocked_Renewals_Scan() )->maybe_migrate( $previous_version );

		$this->assertSame( $expect_scan, $this->has_pending_batch() );
		$this->assertSame( ! $expect_scan, WC_Stripe_Radar_Blocked_Renewals_Scan::is_complete() );
	}

	public function previous_version_provider(): array {
		return [
			'new install'                    => [ false, false ],
			'before the retry was cancelled' => [ '10.6.2', false ],
			'first affected version'         => [ '10.7.0', true ],
			'last affected version'          => [ '11.3.0', true ],
		];
	}

	public function test_maybe_migrate_starts_scan_once(): void {
		$scan = new WC_Stripe_Radar_Blocked_Renewals_Scan();
		$scan->maybe_migrate( '11.3.0' );
		as_unschedule_all_actions( WC_Stripe_Radar_Blocked_Renewals_Scan::BATCH_HOOK, [], WC_Stripe_Action_Scheduler_Service::GROUP_ID );

		$scan->maybe_migrate( '11.3.0' );

		$this->assertFalse( $this->has_pending_batch() );
	}

	/**
	 * @dataProvider storage_provider
	 *
	 * @param bool $use_hpos Whether HPOS is authoritative.
	 */
	public function test_process_batch_flags_affected_subscriptions_and_completes( bool $use_hpos ): void {
		$this->configure_storage( $use_hpos );

		$affected      = $this->create_subscription( 'on-hold', [ 'The automatic retry has been cancelled to prevent further blocked payment attempts.' ] );
		$invoice_sent  = $this->create_subscription( 'on-hold', [ 'The automatic retry has been cancelled to prevent further blocked payment attempts.', 'Email "Customer Renewal Invoice" sent.' ] );
		$plain_decline = $this->create_subscription( 'on-hold', [ 'The card was declined.' ] );
		$not_on_hold   = $this->create_subscription( 'active', [ 'The automatic retry has been cancelled to prevent further blocked payment attempts.' ] );
		$scan          = new WC_Stripe_Radar_Blocked_Renewals_Scan();

		$scan->process_batch();

		$this->assertTrue( $this->is_flagged( $affected ) );
		$this->assertFalse( $this->is_flagged( $invoice_sent ) );
		$this->assertFalse( $this->is_flagged( $plain_decline ) );
		$this->assertFalse( $this->is_flagged( $not_on_hold ) );
		$this->assertFalse( WC_Stripe_Radar_Blocked_Renewals_Scan::is_complete() );
		$this->assertSame( $plain_decline, absint( get_option( 'wc_stripe_radar_blocked_renewals_scan_cursor' ) ) );
		$this->assertTrue( $this->has_pending_batch() );

		$scan->process_batch();

		$this->assertTrue( WC_Stripe_Radar_Blocked_Renewals_Scan::is_complete() );
		$this->assertFalse( get_option( 'wc_stripe_radar_blocked_renewals_scan_cursor' ) );
	}

	public function storage_provider(): array {
		return [
			'HPOS'          => [ true ],
			'posts storage' => [ false ],
		];
	}

	public function test_scan_runs_to_completion_through_action_scheduler(): void {
		$affected = $this->create_subscription( 'on-hold', [ 'The automatic retry has been cancelled to prevent further blocked payment attempts.' ] );
		( new WC_Stripe_Radar_Blocked_Renewals_Scan() )->maybe_migrate( '11.3.0' );

		// The running batch must schedule its successor while it is itself still running.
		$this->run_next_batch();
		$this->assertTrue( $this->is_flagged( $affected ) );
		$this->assertFalse( WC_Stripe_Radar_Blocked_Renewals_Scan::is_complete() );
		$this->assertTrue( $this->has_pending_batch() );

		$this->run_next_batch();
		$this->assertTrue( WC_Stripe_Radar_Blocked_Renewals_Scan::is_complete() );
		$this->assertFalse( $this->has_pending_batch() );
	}

	public function test_process_batch_resumes_after_cursor(): void {
		$already_checked = $this->create_subscription( 'on-hold', [ 'The automatic retry has been cancelled to prevent further blocked payment attempts.' ] );
		$next            = $this->create_subscription( 'on-hold', [ 'The automatic retry has been cancelled to prevent further blocked payment attempts.' ] );
		update_option( 'wc_stripe_radar_blocked_renewals_scan_cursor', $already_checked );

		( new WC_Stripe_Radar_Blocked_Renewals_Scan() )->process_batch();

		$this->assertFalse( $this->is_flagged( $already_checked ) );
		$this->assertTrue( $this->is_flagged( $next ) );
		$this->assertSame( $next, absint( get_option( 'wc_stripe_radar_blocked_renewals_scan_cursor' ) ) );
	}

	public function test_process_batch_continues_after_a_subscription_fails_to_load(): void {
		$broken   = $this->create_subscription( 'on-hold', [] );
		$affected = $this->create_subscription( 'on-hold', [ 'The automatic retry has been cancelled to prevent further blocked payment attempts.' ] );
		WC_Subscriptions::set_wcs_get_subscription(
			function ( $subscription_id ) use ( $broken ) {
				if ( $broken === $subscription_id ) {
					throw new Exception( 'Unreadable subscription.' );
				}
				return $this->subscriptions[ $subscription_id ] ?? false;
			}
		);

		( new WC_Stripe_Radar_Blocked_Renewals_Scan() )->process_batch();

		$this->assertTrue( $this->is_flagged( $affected ) );
		$this->assertSame( $affected, absint( get_option( 'wc_stripe_radar_blocked_renewals_scan_cursor' ) ) );
	}

	public function test_process_batch_does_nothing_once_complete(): void {
		$affected = $this->create_subscription( 'on-hold', [ 'The automatic retry has been cancelled to prevent further blocked payment attempts.' ] );
		update_option( 'wc_stripe_radar_blocked_renewals_scan_complete', 'yes' );

		( new WC_Stripe_Radar_Blocked_Renewals_Scan() )->process_batch();

		$this->assertFalse( $this->is_flagged( $affected ) );
		$this->assertFalse( $this->has_pending_batch() );
	}

	/**
	 * Creates a stored Stripe subscription with a failed renewal order carrying the given notes.
	 *
	 * @param string   $status The subscription status, without the wc- prefix.
	 * @param string[] $notes  Renewal order notes, oldest first.
	 * @return int The subscription ID.
	 */
	private function create_subscription( string $status, array $notes ): int {
		global $wpdb;

		$renewal_order = WC_Helper_Order::create_order();
		$renewal_order->set_status( OrderStatus::FAILED );
		$renewal_order->save();
		foreach ( $notes as $note ) {
			$renewal_order->add_order_note( $note );
		}

		$subscription = new WC_Subscription();
		$subscription->set_payment_method( 'stripe' );
		$subscription->save();
		$subscription->set_status( $status );
		$subscription->set_mock_last_order( $renewal_order );

		// The test double keeps its status in memory, so the stored status the scan queries is written directly.
		if ( WC_Stripe_Woo_Compat_Utils::is_custom_orders_table_enabled() ) {
			$wpdb->update( $wpdb->prefix . 'wc_orders', [ 'status' => 'wc-' . $status ], [ 'id' => $subscription->get_id() ] );
		} else {
			$wpdb->update( $wpdb->posts, [ 'post_status' => 'wc-' . $status ], [ 'ID' => $subscription->get_id() ] );
		}

		$this->subscriptions[ $subscription->get_id() ] = $subscription;

		return $subscription->get_id();
	}

	/**
	 * Returns whether the subscription is flagged.
	 *
	 * @param int $subscription_id The subscription ID.
	 * @return bool
	 */
	private function is_flagged( int $subscription_id ): bool {
		return '' !== wc_get_order( $subscription_id )->get_meta( WC_Stripe_Radar_Blocked_Renewals::RENEWAL_ORDER_META_KEY );
	}

	/**
	 * Returns the IDs of pending scan batches.
	 *
	 * @return int[]
	 */
	private function get_pending_batches(): array {
		return as_get_scheduled_actions(
			[
				'hook'   => WC_Stripe_Radar_Blocked_Renewals_Scan::BATCH_HOOK,
				'args'   => [],
				'group'  => WC_Stripe_Action_Scheduler_Service::GROUP_ID,
				'status' => ActionScheduler_Store::STATUS_PENDING,
			],
			'ids'
		);
	}

	/**
	 * Returns whether a scan batch is pending.
	 *
	 * @return bool
	 */
	private function has_pending_batch(): bool {
		return ! empty( $this->get_pending_batches() );
	}

	/**
	 * Runs the pending scan batch through Action Scheduler, so the plugin's hook registration is exercised too.
	 *
	 * @return void
	 */
	private function run_next_batch(): void {
		$pending = $this->get_pending_batches();
		$this->assertCount( 1, $pending );
		$action_id = (int) reset( $pending );

		ActionScheduler::runner()->process_action( $action_id, 'test' );

		$this->assertSame( ActionScheduler_Store::STATUS_COMPLETE, ActionScheduler::store()->get_status( $action_id ) );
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
