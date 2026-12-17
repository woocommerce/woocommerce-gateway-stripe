<?php

/**
 * Tests for the WC_Stripe_Option_Lock class.
 *
 * @package WooCommerce/Stripe/WC_Stripe_Option_Lock
 *
 * WC_Stripe_Option_Lock_Test Class.
 */
class WC_Stripe_Option_Lock_Test extends WP_UnitTestCase {

	private const LOCK_NAME = 'wc_stripe_test_lock';
	private const TTL       = MINUTE_IN_SECONDS;

	/**
	 * The list of lock names to clean up.
	 *
	 * @var string[]
	 */
	private array $locks_to_clean_up = [];

	/**
	 * Reset the list of locks to clean up.
	 */
	public function setUp(): void {
		parent::setUp();
		$this->locks_to_clean_up = [];
	}

	/**
	 * Remove any locks that were acquired during the test.
	 */
	public function tearDown(): void {
		foreach ( $this->locks_to_clean_up as $lock_name ) {
			WC_Stripe_Option_Lock::force_release( $lock_name );
		}
		$this->locks_to_clean_up = [];
		parent::tearDown();
	}

	/**
	 * A free lock is acquired and the owner value lands in the options table.
	 */
	public function test_acquire_takes_a_free_lock(): void {
		$owner = WC_Stripe_Option_Lock::acquire( self::LOCK_NAME, self::TTL );

		$this->locks_to_clean_up[] = self::LOCK_NAME;

		$this->assertIsString( $owner );
		$this->assertMatchesRegularExpression( '/^\d+:[0-9a-f-]{36}:v2$/', $owner );
		$this->assertSame( $owner, $this->read_lock() );
	}

	/**
	 * Verify the owner value includes the lock expiration timestamp.
	 */
	public function test_acquire_stores_the_expiration_timestamp(): void {
		$before = time();
		$owner  = WC_Stripe_Option_Lock::acquire( self::LOCK_NAME, self::TTL );
		$after  = time();

		$this->locks_to_clean_up[] = self::LOCK_NAME;

		$this->assertIsString( $owner );
		$expires_at = (int) strtok( $owner, ':' );
		$this->assertGreaterThanOrEqual( $before + self::TTL, $expires_at );
		$this->assertLessThanOrEqual( $after + self::TTL, $expires_at );
		$this->assertFalse( WC_Stripe_Option_Lock::is_lock_owner_expired( $owner ) );
	}

	/**
	 * An existing lock is respected or reclaimed depending on whether it expired.
	 * Invalid lock formats are left as-is.
	 *
	 * @param int|null $offset          The offset from the current time to use for the seeded value.
	 * @param string   $lock_owner      The owner of the lock.
	 * @param string   $lock_format     The format of the lock.
	 * @param bool     $expect_acquired Whether the caller should get the lock.
	 * @dataProvider provide_held_lock_values
	 */
	public function test_acquire_respects_or_reclaims_a_held_lock( ?int $offset, string $lock_owner, string $lock_format, bool $expect_acquired ): void {
		$current_time = time();
		if ( null === $offset ) {
			$timestamp = '';
		} else {
			$timestamp = (string) ( $current_time + $offset );
		}

		$lock_value = $this->insert_lock( self::LOCK_NAME, $timestamp, $lock_owner, $lock_format );

		$owner = WC_Stripe_Option_Lock::acquire( self::LOCK_NAME, self::TTL );

		if ( $expect_acquired ) {
			$this->assertIsString( $owner );
			$this->assertSame( $owner, $this->read_lock(), 'The reclaimed row must carry the new owner.' );
		} else {
			$this->assertNull( $owner );
			$this->assertSame( $lock_value, $this->read_lock(), 'A live lock must not be touched.' );
		}
	}

	/**
	 * Data provider for {@see test_acquire_respects_or_reclaims_a_held_lock()}.
	 *
	 * @return array
	 */
	public function provide_held_lock_values(): array {
		$fresh = -5;
		$stale = -( self::TTL + 5 );

		return [
			'unexpired v2 lock'            => [ self::TTL, 'other-request', 'v2', false ],
			'expired v2 lock'              => [ $fresh, 'crashed-request', 'v2', true ],
			'fresh legacy lock with token' => [ $fresh, 'other-request', '', false ],
			'stale legacy lock with token' => [ $stale, 'crashed-request', '', true ],
			'fresh legacy timestamp'       => [ $fresh, '', '', false ],
			'stale legacy timestamp'       => [ $stale, '', '', true ],
			'unknown format version'       => [ $stale, 'other-request', 'v3', false ],
			'unparseable value'            => [ null, 'garbage', '', false ],
		];
	}

	/**
	 * A lock read through the options API before it was written, or while it held a stale owner,
	 * must show the new owner after acquisition even though the row is written directly.
	 *
	 * @param int|null $offset      The offset from the current time to use for the seeded value.
	 * @param string   $lock_owner  The owner of the lock.
	 * @param string   $lock_format The format of the lock.
	 * @dataProvider provide_cached_option_states
	 */
	public function test_acquire_refreshes_the_options_cache( ?int $offset, string $lock_owner = '', string $lock_format = '' ): void {
		$expected_option_value = false;
		if ( null !== $offset ) {
			$expected_option_value = $this->insert_lock( self::LOCK_NAME, time() + $offset, $lock_owner, $lock_format );
		}

		// Prime the options cache: a miss lands in `notoptions`, a hit caches the stale value.
		$this->assertSame( $expected_option_value, get_option( self::LOCK_NAME ) );

		$owner = WC_Stripe_Option_Lock::acquire( self::LOCK_NAME, self::TTL );

		$this->assertIsString( $owner );
		$this->assertSame( $owner, get_option( self::LOCK_NAME ) );
	}

	/**
	 * Data provider for {@see test_acquire_refreshes_the_options_cache()}.
	 *
	 * @return array
	 */
	public function provide_cached_option_states(): array {
		return [
			'cached miss on a free lock'    => [ null, '', '' ],
			'cached stale owner'            => [ -5, 'crashed-request', 'v2' ],
			'cached stale legacy owner'     => [ -( self::TTL + 5 ), 'crashed-request', '' ],
			'cached stale legacy timestamp' => [ -( self::TTL + 5 ), '', '' ],
		];
	}

	/**
	 * Two requests can read the same expired lock. Only the one whose compare-and-swap lands
	 * gets it; the other must not believe it holds the lock.
	 */
	public function test_acquire_loses_a_contested_stale_reclaim(): void {
		global $wpdb;

		$rival_owner = ( time() + self::TTL ) . ':rival-request:v2';
		$this->insert_lock( self::LOCK_NAME, time() - 5, 'crashed-request', 'v2' );

		// The rival reclaims the stale lock after this request has read it but before its swap runs.
		$rival_reclaims = static function ( $query ) use ( &$rival_reclaims, $wpdb, $rival_owner ) {
			if ( is_string( $query ) && 0 === stripos( ltrim( $query ), 'UPDATE' ) && false !== strpos( $query, self::LOCK_NAME ) ) {
				remove_filter( 'query', $rival_reclaims );
				$wpdb->update( $wpdb->options, [ 'option_value' => $rival_owner ], [ 'option_name' => self::LOCK_NAME ] );
			}
			return $query;
		};
		add_filter( 'query', $rival_reclaims );

		try {
			$owner = WC_Stripe_Option_Lock::acquire( self::LOCK_NAME, self::TTL );
		} finally {
			remove_filter( 'query', $rival_reclaims );
		}

		$this->assertNull( $owner );
		$this->assertSame( $rival_owner, $this->read_lock() );
	}

	/**
	 * Releasing with the owner value removes the row and drops the cached option value.
	 */
	public function test_release_removes_an_owned_lock(): void {
		$owner = WC_Stripe_Option_Lock::acquire( self::LOCK_NAME, self::TTL );
		// Prime the options cache the way a consumer that reads the lock through the options API would.
		$this->assertSame( $owner, get_option( self::LOCK_NAME ) );

		WC_Stripe_Option_Lock::release( self::LOCK_NAME, $owner );

		$this->assertNull( $this->read_lock() );
		$this->assertFalse( get_option( self::LOCK_NAME ) );
	}

	/**
	 * A holder that lost its lock to a reclaim must not remove the new owner's lock.
	 */
	public function test_release_ignores_a_lock_owned_by_another_request(): void {
		$rival_owner = $this->insert_lock( self::LOCK_NAME, time() + self::TTL, 'rival-request', 'v2' );

		WC_Stripe_Option_Lock::release( self::LOCK_NAME, ( time() + self::TTL - 10 ) . ':stale-owner:v2' );

		$this->assertSame( $rival_owner, $this->read_lock() );
	}

	/**
	 * Forced release removes the lock whoever holds it.
	 */
	public function test_force_release_removes_any_lock(): void {
		$this->insert_lock( self::LOCK_NAME, time() + self::TTL, 'other-request', 'v2' );

		WC_Stripe_Option_Lock::force_release( self::LOCK_NAME );

		$this->assertNull( $this->read_lock() );
	}

	/**
	 * Only a v2 owner value says when it expires; anything else is reported as unknown so
	 * callers do not treat an unreadable lock as either free or held.
	 *
	 * @param int|null    $offset      The offset from the current time to use for the seeded value.
	 * @param string|null $lock_suffix The suffix to use for the seeded value.
	 * @param bool|null   $expected    The expected result.
	 * @dataProvider provide_lock_owner_values
	 */
	public function test_is_lock_owner_expired( ?int $offset, ?string $lock_suffix, ?bool $expected ): void {
		if ( null === $offset ) {
			$owner = $lock_suffix;
		} else {
			$owner = (string) ( time() + $offset );
			if ( null !== $lock_suffix ) {
				$owner .= $lock_suffix;
			}
		}
		$this->assertSame( $expected, WC_Stripe_Option_Lock::is_lock_owner_expired( $owner ) );
	}

	/**
	 * Data provider for {@see test_is_lock_owner_expired()}.
	 *
	 * @return array<string, array{0: string|null, 1: bool|null}>
	 */
	public function provide_lock_owner_values(): array {
		return [
			'no owner'                => [ null, null, null ],
			'empty value'             => [ null, '', null ],
			'unexpired v2 owner'      => [ MINUTE_IN_SECONDS, ':token:v2', false ],
			'expired v2 owner'        => [ - MINUTE_IN_SECONDS, ':token:v2', true ],
			'legacy owner with token' => [ - DAY_IN_SECONDS, ':token', null ],
			'legacy bare timestamp'   => [ - DAY_IN_SECONDS, '', null ],
			'unknown format version'  => [ MINUTE_IN_SECONDS, ':token:v3', null ],
			'non-numeric expiration'  => [ null, 'soon:token:v2', null ],
			'negative expiration'     => [ null, '-5:token:v2', null ],
			'zero expiration'         => [ null, '0:token:v2', null ],
			'missing expiration'      => [ null, ':token:v2', null ],
			'unparseable value'       => [ null, 'garbage', null ],
		];
	}

	/**
	 * Ensure we read directly from the table, even when the options cache has been primed.
	 */
	public function test_get_lock_owner_reads_the_stored_value_past_the_options_cache(): void {
		$this->assertNull( WC_Stripe_Option_Lock::get_lock_owner( self::LOCK_NAME ) );

		// Prime `notoptions` with a miss, then write the row behind the cache's back.
		$this->assertFalse( get_option( self::LOCK_NAME ) );

		$owner = $this->insert_lock( self::LOCK_NAME, time() + self::TTL, 'other-request', 'v2' );

		$this->assertSame( $owner, WC_Stripe_Option_Lock::get_lock_owner( self::LOCK_NAME ) );
	}

	/**
	 * Inserts a lock row directly so the options cache is not involved.
	 * Also ensures that the lock will be cleaned up after the test.
	 *
	 * @param string     $lock_name      The name of the lock.
	 * @param string|int $lock_timestamp The timestamp of the lock.
	 * @param string     $lock_owner     The owner of the lock.
	 * @param string     $lock_format    The format of the lock.
	 * @return string The value of the lock.
	 */
	private function insert_lock( string $lock_name, $lock_timestamp, string $lock_owner, string $lock_format ): string {
		$lock_value                = WC_Stripe_Option_Lock_Test_Helper::insert_lock( $lock_name, $lock_timestamp, $lock_owner, $lock_format );
		$this->locks_to_clean_up[] = $lock_name;

		return $lock_value;
	}

	/**
	 * The cleanup removes legacy lock rows older than a day and v2 lock rows that expired more than
	 * a few minutes ago under the known lock names, and keeps live locks, rows in a format a lock
	 * family never wrote, and options that only look similar.
	 *
	 * @param string   $name           The option name.
	 * @param int|null $offset         The offset from the current time to use for the option value/timestamp.
	 * @param string   $lock_owner     The owner of the lock.
	 * @param string   $lock_format    The format of the lock.
	 * @param bool     $expect_deleted Whether the cleanup removes the row.
	 *
	 * @dataProvider provide_cleanup_rows
	 *
	 * @return void
	 */
	public function test_delete_stale_locks_removes_only_abandoned_lock_rows( string $name, ?int $offset, string $lock_owner, string $lock_format, bool $expect_deleted ): void {
		global $wpdb;

		$lock_timestamp = '';
		if ( null !== $offset ) {
			$lock_timestamp = time() + $offset;
		}

		$this->insert_lock( $name, $lock_timestamp, $lock_owner, $lock_format );

		WC_Stripe_Option_Lock::delete_stale_locks( 50 );

		$exists = (bool) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name = %s", $name ) );
		$this->assertSame( ! $expect_deleted, $exists );
	}

	/**
	 * Data provider for {@see test_delete_stale_locks_removes_only_abandoned_lock_rows()}.
	 *
	 * @return array<string, array{0: string, 1: string, 2: bool}>
	 */
	public function provide_cleanup_rows(): array {
		$legacy_abandoned = [ -2 * DAY_IN_SECONDS, 'owner', '' ];
		$legacy_live      = [ -30, 'owner', '' ];
		$v2_abandoned     = [ -10 * MINUTE_IN_SECONDS, 'owner', 'v2' ];
		$v2_just_expired  = [ -MINUTE_IN_SECONDS, 'owner', 'v2' ];
		$v2_live          = [ MINUTE_IN_SECONDS, 'owner', 'v2' ];

		return [
			// Families that predate the v2 format may hold either format.
			'abandoned legacy charge lock'            => [ 'wc_stripe_checkout_charge_lock_abc', $legacy_abandoned[0], $legacy_abandoned[1], $legacy_abandoned[2], true ],
			'live legacy charge lock'                 => [ 'wc_stripe_checkout_charge_lock_def', $legacy_live[0], $legacy_live[1], $legacy_live[2], false ],
			'abandoned v2 charge lock'                => [ 'wc_stripe_checkout_charge_lock_abc', $v2_abandoned[0], $v2_abandoned[1], $v2_abandoned[2], true ],
			'v2 charge lock inside the grace window'  => [ 'wc_stripe_checkout_charge_lock_def', $v2_just_expired[0], $v2_just_expired[1], $v2_just_expired[2], false ],
			'live v2 charge lock'                     => [ 'wc_stripe_checkout_charge_lock_ghi', $v2_live[0], $v2_live[1], $v2_live[2], false ],
			'abandoned legacy session lock'           => [ 'wc_stripe_checkout_session_lock_abc', $legacy_abandoned[0], $legacy_abandoned[1], $legacy_abandoned[2], true ],
			'live legacy session lock'                => [ 'wc_stripe_checkout_session_lock_def', $legacy_live[0], $legacy_live[1], $legacy_live[2], false ],
			'abandoned bare-timestamp lock'           => [ 'wc_stripe_user_customer_lock_42', $legacy_abandoned[0], $legacy_abandoned[1], $legacy_abandoned[2], true ],
			'abandoned legacy fixed-name lock'        => [ 'wc_stripe_agentic_sync_lock', $legacy_abandoned[0], $legacy_abandoned[1], $legacy_abandoned[2], true ],
			'abandoned v2 session lock'               => [ 'wc_stripe_checkout_session_lock_ghi', $v2_abandoned[0], $v2_abandoned[1], $v2_abandoned[2], true ],
			'v2 session lock inside the grace window' => [ 'wc_stripe_checkout_session_lock_jkl', $v2_just_expired[0], $v2_just_expired[1], $v2_just_expired[2], false ],
			'live v2 session lock'                    => [ 'wc_stripe_checkout_session_lock_mno', $v2_live[0], $v2_live[1], $v2_live[2], false ],
			'abandoned v2 fixed-name lock'            => [ 'wc_stripe_agentic_sync_lock', $v2_abandoned[0], $v2_abandoned[1], $v2_abandoned[2], true ],
			'abandoned legacy order payment lock'     => [ 'wc_stripe_order_payment_lock_123', $legacy_abandoned[0], $legacy_abandoned[1], $legacy_abandoned[2], true ],
			'live legacy order payment lock'          => [ 'wc_stripe_order_payment_lock_456', $legacy_live[0], $legacy_live[1], $legacy_live[2], false ],
			'abandoned v2 order payment lock'         => [ 'wc_stripe_order_payment_lock_123', $v2_abandoned[0], $v2_abandoned[1], $v2_abandoned[2], true ],
			'live v2 order payment lock'              => [ 'wc_stripe_order_payment_lock_456', $v2_live[0], $v2_live[1], $v2_live[2], false ],
			'abandoned legacy payment method lock'    => [ 'wc_stripe_payment_method_lock_' . md5( 'pm_123' ), $legacy_abandoned[0], $legacy_abandoned[1], $legacy_abandoned[2], true ],
			'live legacy payment method lock'         => [ 'wc_stripe_payment_method_lock_' . md5( 'pm_456' ), $legacy_live[0], $legacy_live[1], $legacy_live[2], false ],
			'abandoned v2 payment method lock'        => [ 'wc_stripe_payment_method_lock_' . md5( 'pm_321' ), $v2_abandoned[0], $v2_abandoned[1], $v2_abandoned[2], true ],
			'live v2 payment method lock'             => [ 'wc_stripe_payment_method_lock_' . md5( 'pm_654' ), $v2_live[0], $v2_live[1], $v2_live[2], false ],
			'abandoned legacy intent lock'            => [ 'wc_stripe_intent_lock_pi_123', $legacy_abandoned[0], $legacy_abandoned[1], $legacy_abandoned[2], true ],
			'live legacy intent lock'                 => [ 'wc_stripe_intent_lock_pi_456', $legacy_live[0], $legacy_live[1], $legacy_live[2], false ],
			'abandoned v2 intent lock'                => [ 'wc_stripe_intent_lock_pi_321', $v2_abandoned[0], $v2_abandoned[1], $v2_abandoned[2], true ],
			'live v2 intent lock'                     => [ 'wc_stripe_intent_lock_pi_654', $v2_live[0], $v2_live[1], $v2_live[2], false ],
			// Options outside the known lock names.
			'fixed-name look-alike kept'              => [ 'wc_stripe_agentic_sync_lock_backup', $legacy_abandoned[0], $legacy_abandoned[1], $legacy_abandoned[2], false ],
			'v2 fixed-name look-alike kept'           => [ 'wc_stripe_agentic_sync_lock_backup', $v2_abandoned[0], $v2_abandoned[1], $v2_abandoned[2], false ],
			'old option outside the prefixes'         => [ 'wc_stripe_other_lock_1', $legacy_abandoned[0], $legacy_abandoned[1], $legacy_abandoned[2], false ],
			'v2 option outside the prefixes'          => [ 'wc_stripe_other_lock_1', $v2_abandoned[0], $v2_abandoned[1], $v2_abandoned[2], false ],
			'underscore is not a wildcard'            => [ 'wc_stripe_checkout_sessionXlock_1', $legacy_abandoned[0], $legacy_abandoned[1], $legacy_abandoned[2], false ],
		];
	}

	/**
	 * Ensure that deletion limit applies across both lock formats.
	 *
	 * @return void
	 */
	public function test_delete_stale_locks_shares_the_limit_across_formats(): void {
		global $wpdb;

		$start_time = time();
		$values     = [
			'legacy_a' => [ $start_time - 2 * DAY_IN_SECONDS, 'owner', '' ],
			'legacy_b' => [ $start_time - 2 * DAY_IN_SECONDS, 'owner', '' ],
			'v2_a'     => [ $start_time - 10 * MINUTE_IN_SECONDS, 'owner', 'v2' ],
			'v2_b'     => [ $start_time - 10 * MINUTE_IN_SECONDS, 'owner', 'v2' ],
		];
		foreach ( $values as $suffix => $lock_elements ) {
			$this->insert_lock( 'wc_stripe_checkout_session_lock_' . $suffix, $lock_elements[0], $lock_elements[1], $lock_elements[2] );
		}

		$this->assertSame( 3, WC_Stripe_Option_Lock::delete_stale_locks( 3 ) );
		$this->assertSame( 1, WC_Stripe_Option_Lock::delete_stale_locks( 3 ) );
	}

	/**
	 * The daily cleanup is scheduled once, and unscheduling removes it.
	 *
	 * @return void
	 */
	public function test_daily_cleanup_is_scheduled_once_and_can_be_unscheduled(): void {
		WC_Stripe_Option_Lock::unschedule_daily_cleanup();

		WC_Stripe_Option_Lock::maybe_schedule_daily_cleanup();
		WC_Stripe_Option_Lock::maybe_schedule_daily_cleanup();

		$pending = as_get_scheduled_actions(
			[
				'hook'   => WC_Stripe_Option_Lock::CLEANUP_ACTION,
				'status' => ActionScheduler_Store::STATUS_PENDING,
			],
			'ids'
		);
		$this->assertCount( 1, $pending );

		WC_Stripe_Option_Lock::unschedule_daily_cleanup();
		$this->assertFalse( as_has_scheduled_action( WC_Stripe_Option_Lock::CLEANUP_ACTION ) );
	}

	/**
	 * The cleanup stops at the limit, so one run cannot delete an unbounded number of rows.
	 *
	 * @return void
	 */
	public function test_delete_stale_locks_respects_the_limit(): void {
		global $wpdb;

		$suffixes = [ 'a', 'b', 'c' ];
		foreach ( $suffixes as $suffix ) {
			$this->insert_lock( 'wc_stripe_checkout_session_lock_' . $suffix, time() - 2 * DAY_IN_SECONDS, 'owner', 'v2' );
		}

		$this->assertSame( 2, WC_Stripe_Option_Lock::delete_stale_locks( 2 ) );
		$this->assertSame( 1, WC_Stripe_Option_Lock::delete_stale_locks( 2 ) );
	}

	/**
	 * When a full batch is deleted, the cleanup enqueues another batch instead of waiting a day.
	 *
	 * @return void
	 */
	public function test_cleanup_reenqueues_another_batch_after_a_full_batch(): void {
		global $wpdb;

		as_unschedule_all_actions( WC_Stripe_Option_Lock::CLEANUP_ACTION, [], 'woocommerce-gateway-stripe' );

		// Seed a full batch of abandoned locks so one run deletes the batch limit and may leave rows behind.
		$stale  = (string) ( time() - 2 * DAY_IN_SECONDS );
		$rows   = [];
		$params = [];
		for ( $i = 0; $i < 500; $i++ ) {
			$lock_name = 'wc_stripe_checkout_session_lock_' . $i;
			$rows[]    = '(%s, %s, %s)';
			$params[]  = $lock_name;
			$params[]  = $stale . ':owner';
			$params[]  = 'off';

			$this->locks_to_clean_up[] = $lock_name;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		$wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES " . implode( ',', $rows ), $params ) );

		WC_Stripe_Option_Lock::cleanup_stale_locks();

		try {
			$this->assertTrue( as_has_scheduled_action( WC_Stripe_Option_Lock::CLEANUP_ACTION, [], 'woocommerce-gateway-stripe' ) );
		} finally {
			as_unschedule_all_actions( WC_Stripe_Option_Lock::CLEANUP_ACTION, [], 'woocommerce-gateway-stripe' );
		}
	}

	/**
	 * When fewer than a full batch is deleted, the cleanup does not enqueue another batch.
	 *
	 * @return void
	 */
	public function test_cleanup_does_not_reenqueue_below_a_full_batch(): void {
		global $wpdb;

		as_unschedule_all_actions( WC_Stripe_Option_Lock::CLEANUP_ACTION, [], 'woocommerce-gateway-stripe' );

		$this->insert_lock( 'wc_stripe_checkout_session_lock_single', time() - 2 * DAY_IN_SECONDS, 'owner', 'v2' );

		WC_Stripe_Option_Lock::cleanup_stale_locks();

		$this->assertFalse( as_has_scheduled_action( WC_Stripe_Option_Lock::CLEANUP_ACTION, [], 'woocommerce-gateway-stripe' ) );
	}

	/**
	 * Reads the lock row straight from the database.
	 *
	 * @return string|null The stored owner value, or null when no lock row exists.
	 */
	private function read_lock(): ?string {
		global $wpdb;

		$value = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::LOCK_NAME ) );

		return is_string( $value ) ? $value : null;
	}
}
