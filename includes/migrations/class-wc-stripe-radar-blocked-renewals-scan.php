<?php
/**
 * Class WC_Stripe_Radar_Blocked_Renewals_Scan
 */

defined( 'ABSPATH' ) || exit;

/**
 * Flags, once, the subscriptions that Radar-blocked renewals left on hold before 11.4.0 without asking the customer to pay.
 *
 * Runs in Action Scheduler batches, since a large store can have many subscriptions on hold. See
 * WC_Stripe_Radar_Blocked_Renewals for how affected subscriptions are identified and shown to the merchant.
 *
 * @since x.x.x
 */
final class WC_Stripe_Radar_Blocked_Renewals_Scan {

	/**
	 * Action Scheduler hook that processes one batch.
	 *
	 * @var string
	 */
	public const BATCH_HOOK = 'wc_stripe_radar_blocked_renewals_scan_batch';

	/**
	 * Option set when the scan is started, so it is started at most once.
	 *
	 * @var string
	 */
	private const STARTED_OPTION = 'wc_stripe_radar_blocked_renewals_scan_started';

	/**
	 * Option set when every subscription on hold has been checked.
	 *
	 * @var string
	 */
	private const COMPLETE_OPTION = 'wc_stripe_radar_blocked_renewals_scan_complete';

	/**
	 * Option holding the highest subscription ID checked so far.
	 *
	 * @var string
	 */
	private const CURSOR_OPTION = 'wc_stripe_radar_blocked_renewals_scan_cursor';

	/**
	 * First version that cancelled the retry of a Radar-blocked renewal, so the first one that could leave affected subscriptions.
	 *
	 * @var string
	 */
	private const FIRST_AFFECTED_VERSION = '10.7.0';

	/**
	 * Subscriptions checked per batch. Each check loads the subscription, its latest renewal order and that order's notes.
	 *
	 * @var int
	 */
	private const BATCH_SIZE = 50;

	/**
	 * Starts the scan after an upgrade from a version that could leave affected subscriptions.
	 *
	 * @param string|false $previous_version The plugin version recorded before this upgrade, or false on a new install.
	 * @return void
	 */
	public function maybe_migrate( $previous_version = false ): void {
		if ( 'yes' === get_option( self::STARTED_OPTION ) ) {
			return;
		}

		update_option( self::STARTED_OPTION, 'yes', false );

		// Without Subscriptions active its subscriptions cannot be loaded, so they are not scanned later either.
		if ( ! is_string( $previous_version ) || version_compare( $previous_version, self::FIRST_AFFECTED_VERSION, '<' ) || ! WC_Stripe_Subscriptions_Helper::is_subscriptions_enabled() ) {
			self::mark_complete();
			return;
		}

		$this->schedule_batch();
	}

	/**
	 * Checks the next batch of subscriptions on hold, then schedules the following batch.
	 *
	 * @return void
	 */
	public function process_batch(): void {
		if ( self::is_complete() ) {
			return;
		}

		if ( ! WC_Stripe_Subscriptions_Helper::is_subscriptions_enabled() || ! function_exists( 'wcs_get_subscription' ) ) {
			self::mark_complete();
			return;
		}

		$cursor           = absint( get_option( self::CURSOR_OPTION, 0 ) );
		$subscription_ids = $this->get_on_hold_subscription_ids_after( $cursor );
		if ( null === $subscription_ids ) {
			// A database error is likely temporary, so try the same batch again later.
			$this->schedule_batch( HOUR_IN_SECONDS );
			return;
		}

		if ( empty( $subscription_ids ) ) {
			self::mark_complete();
			return;
		}

		$detector = new WC_Stripe_Radar_Blocked_Renewals();
		foreach ( $subscription_ids as $subscription_id ) {
			try {
				$detector->maybe_flag_subscription( wcs_get_subscription( $subscription_id ) );
			} catch ( Throwable $e ) {
				// One unreadable subscription must not stop the scan.
				WC_Stripe_Logger::warning(
					'Unable to check a subscription for a Stripe Radar-blocked renewal.',
					[
						'subscription_id' => $subscription_id,
						'error'           => $e->getMessage(),
					]
				);
			}
		}

		update_option( self::CURSOR_OPTION, max( $subscription_ids ), false );
		$this->schedule_batch();
	}

	/**
	 * Returns whether every subscription on hold has been checked.
	 *
	 * @return bool
	 */
	public static function is_complete(): bool {
		return 'yes' === get_option( self::COMPLETE_OPTION );
	}

	/**
	 * Records that the scan has finished.
	 *
	 * @return void
	 */
	private static function mark_complete(): void {
		update_option( self::COMPLETE_OPTION, 'yes', false );
		delete_option( self::CURSOR_OPTION );
	}

	/**
	 * Schedules the next batch unless one is already pending.
	 *
	 * @param int $delay Seconds to wait before running it.
	 * @return void
	 */
	private function schedule_batch( int $delay = 0 ): void {
		// Only pending actions count: as_has_scheduled_action() also matches the running batch that is scheduling its successor.
		$pending = as_get_scheduled_actions(
			[
				'hook'     => self::BATCH_HOOK,
				'args'     => [],
				'group'    => WC_Stripe_Action_Scheduler_Service::GROUP_ID,
				'status'   => ActionScheduler_Store::STATUS_PENDING,
				'per_page' => 1,
			],
			'ids'
		);
		if ( ! empty( $pending ) ) {
			return;
		}

		as_schedule_single_action( time() + $delay, self::BATCH_HOOK, [], WC_Stripe_Action_Scheduler_Service::GROUP_ID );
	}

	/**
	 * Returns the IDs of the next subscriptions on hold, in ID order after the cursor.
	 *
	 * The cursor is an ID rather than a page number: a subscription leaving on-hold between batches would shift
	 * every later page and make the scan skip a subscription.
	 *
	 * @param int $cursor The highest subscription ID already checked.
	 * @return int[]|null Null on a database error.
	 */
	private function get_on_hold_subscription_ids_after( int $cursor ): ?array {
		global $wpdb;

		$wpdb->last_error = '';

		if ( WC_Stripe_Woo_Compat_Utils::is_custom_orders_table_enabled() ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$ids = $wpdb->get_col(
				$wpdb->prepare(
					'SELECT id FROM %i WHERE type = %s AND status = %s AND id > %d ORDER BY id ASC LIMIT %d',
					$wpdb->prefix . 'wc_orders',
					'shop_subscription',
					'wc-on-hold',
					$cursor,
					self::BATCH_SIZE
				)
			);
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$ids = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT ID FROM {$wpdb->posts} WHERE post_type = %s AND post_status = %s AND ID > %d ORDER BY ID ASC LIMIT %d",
					'shop_subscription',
					'wc-on-hold',
					$cursor,
					self::BATCH_SIZE
				)
			);
		}

		if ( ! empty( $wpdb->last_error ) || ! is_array( $ids ) ) {
			WC_Stripe_Logger::warning( 'Unable to query subscriptions on hold while scanning for Stripe Radar-blocked renewals.' );
			return null;
		}

		return array_map( 'absint', $ids );
	}
}
