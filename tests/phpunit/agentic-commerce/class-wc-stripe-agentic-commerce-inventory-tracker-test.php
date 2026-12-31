<?php
/**
 * Tests for WC_Stripe_Agentic_Commerce_Inventory_Tracker
 *
 * @package WooCommerce\Stripe\Tests
 */

/**
 * Class WC_Stripe_Agentic_Commerce_Inventory_Tracker_Test
 *
 * Tests incremental inventory update tracking and CSV feed generation.
 */
class WC_Stripe_Agentic_Commerce_Inventory_Tracker_Test extends WP_UnitTestCase {

	/**
	 * System under test.
	 *
	 * @var WC_Stripe_Agentic_Commerce_Inventory_Tracker
	 */
	private $sut;

	/**
	 * Setup test environment.
	 *
	 * @return void
	 */
	public function setUp(): void {
		parent::setUp();

		delete_option( WC_Stripe_Agentic_Commerce_Inventory_Tracker::PENDING_UPDATES_OPTION );
		$this->sut = new WC_Stripe_Agentic_Commerce_Inventory_Tracker();
	}

	/**
	 * Cleanup after each test.
	 *
	 * @return void
	 */
	public function tearDown(): void {
		delete_option( WC_Stripe_Agentic_Commerce_Inventory_Tracker::PENDING_UPDATES_OPTION );
		delete_option( WC_Stripe_Agentic_Commerce_Inventory_Tracker::PENDING_ARCHIVES_OPTION );
		delete_option( WC_Stripe_Agentic_Commerce_Integration::ENABLED_OPTION );
		delete_option( WC_Stripe_Agentic_Commerce_Integration::WEBHOOK_SECRET_OPTION );
		WC_Stripe_API::set_secret_key( '' );
		remove_all_filters( 'wc_stripe_agentic_commerce_files_api_pre_request' );
		remove_all_filters( 'wc_stripe_agentic_commerce_import_set_pre_request' );

		// Remove any action hooks registered by this test's sut to prevent leaking into subsequent tests.
		if ( isset( $this->sut ) ) {
			remove_action( 'woocommerce_product_set_stock', [ $this->sut, 'track_stock_change' ] );
			remove_action( 'woocommerce_variation_set_stock', [ $this->sut, 'track_stock_change' ] );
			remove_action( WC_Stripe_Agentic_Commerce_Inventory_Tracker::SCHEDULED_ACTION, [ $this->sut, 'sync_inventory' ] );
			remove_action( 'before_delete_post', [ $this->sut, 'maybe_track_product_archive' ] );
			remove_action( 'wp_trash_post', [ $this->sut, 'maybe_track_product_archive' ] );
			remove_action( 'transition_post_status', [ $this->sut, 'handle_status_transition' ] );
			remove_action( 'woocommerce_product_type_changed', [ $this->sut, 'handle_product_type_change' ] );
			remove_action( WC_Stripe_Agentic_Commerce_Inventory_Tracker::ARCHIVE_SCHEDULED_ACTION, [ $this->sut, 'sync_archives' ] );
		}

		// Reset the static secret key cache to prevent leaking into subsequent tests.
		WC_Stripe_API::set_secret_key( '' );

		parent::tearDown();
	}

	// -------------------------------------------------------------------------
	// Constants
	// -------------------------------------------------------------------------

	/**
	 * Test class constants are defined correctly.
	 *
	 * @return void
	 */
	public function test_constants() {
		$this->assertEquals( 'wc_stripe_agentic_pending_inventory', WC_Stripe_Agentic_Commerce_Inventory_Tracker::PENDING_UPDATES_OPTION );
		$this->assertEquals( 'wc_stripe_agentic_pending_archives', WC_Stripe_Agentic_Commerce_Inventory_Tracker::PENDING_ARCHIVES_OPTION );
		$this->assertEquals( 'wc_stripe_agentic_commerce_sync_inventory', WC_Stripe_Agentic_Commerce_Inventory_Tracker::SCHEDULED_ACTION );
		$this->assertEquals( 'wc_stripe_agentic_commerce_sync_archives', WC_Stripe_Agentic_Commerce_Inventory_Tracker::ARCHIVE_SCHEDULED_ACTION );
		$this->assertEquals( 1000, WC_Stripe_Agentic_Commerce_Inventory_Tracker::MAX_PENDING_UPDATES );
		$this->assertEquals( 60, WC_Stripe_Agentic_Commerce_Inventory_Tracker::BATCH_DELAY_SECONDS );
	}

	// -------------------------------------------------------------------------
	// register_hooks
	// -------------------------------------------------------------------------

	/**
	 * Test register_hooks does not attach hooks when the merchant setting is disabled.
	 *
	 * @return void
	 */
	public function test_register_hooks_skips_when_merchant_setting_disabled() {
		// ENABLED_OPTION not set — defaults to 'no'.
		$this->sut->register_hooks();

		$this->assertFalse( has_action( 'woocommerce_product_set_stock', [ $this->sut, 'track_stock_change' ] ) );
		$this->assertFalse( has_action( 'woocommerce_variation_set_stock', [ $this->sut, 'track_stock_change' ] ) );
		$this->assertFalse( has_action( WC_Stripe_Agentic_Commerce_Inventory_Tracker::SCHEDULED_ACTION, [ $this->sut, 'sync_inventory' ] ) );
	}

	public function test_register_hooks_attaches_stock_hooks() {
		update_option( WC_Stripe_Agentic_Commerce_Integration::ENABLED_OPTION, 'yes' );
		$this->sut->register_hooks();

		$this->assertNotFalse( has_action( 'woocommerce_product_set_stock', [ $this->sut, 'track_stock_change' ] ) );
		$this->assertNotFalse( has_action( 'woocommerce_variation_set_stock', [ $this->sut, 'track_stock_change' ] ) );
	}

	/**
	 * Test register_hooks attaches the sync action handler.
	 *
	 * @return void
	 */
	public function test_register_hooks_attaches_sync_action() {
		update_option( WC_Stripe_Agentic_Commerce_Integration::ENABLED_OPTION, 'yes' );
		$this->sut->register_hooks();

		$this->assertNotFalse(
			has_action(
				WC_Stripe_Agentic_Commerce_Inventory_Tracker::SCHEDULED_ACTION,
				[ $this->sut, 'sync_inventory' ]
			)
		);
	}

	/**
	 * Test register_hooks attaches archive hooks.
	 *
	 * Uses before_delete_post and wp_trash_post (WordPress-level hooks) rather than
	 * the WooCommerce data-store hooks, which only fire through the REST API.
	 *
	 * @return void
	 */
	public function test_register_hooks_attaches_archive_hooks() {
		update_option( WC_Stripe_Agentic_Commerce_Integration::ENABLED_OPTION, 'yes' );
		$this->sut->register_hooks();

		$this->assertNotFalse( has_action( 'before_delete_post', [ $this->sut, 'maybe_track_product_archive' ] ) );
		$this->assertNotFalse( has_action( 'wp_trash_post', [ $this->sut, 'maybe_track_product_archive' ] ) );
		$this->assertNotFalse( has_action( 'transition_post_status', [ $this->sut, 'handle_status_transition' ] ) );
		$this->assertNotFalse( has_action( 'woocommerce_product_type_changed', [ $this->sut, 'handle_product_type_change' ] ) );
		$this->assertNotFalse(
			has_action(
				WC_Stripe_Agentic_Commerce_Inventory_Tracker::ARCHIVE_SCHEDULED_ACTION,
				[ $this->sut, 'sync_archives' ]
			)
		);
	}

	// -------------------------------------------------------------------------
	// schedule_pending_archive_flush
	// -------------------------------------------------------------------------

	/**
	 * The flush schedules the archive action only when rows are pending.
	 *
	 * @param bool $has_pending     Whether an archive row is queued.
	 * @param bool $expect_schedule Whether the archive action must be scheduled.
	 * @dataProvider provide_pending_archive_flush_cases
	 */
	public function test_schedule_pending_archive_flush( bool $has_pending, bool $expect_schedule ): void {
		as_unschedule_all_actions( WC_Stripe_Agentic_Commerce_Inventory_Tracker::ARCHIVE_SCHEDULED_ACTION );

		if ( $has_pending ) {
			update_option(
				WC_Stripe_Agentic_Commerce_Inventory_Tracker::PENDING_ARCHIVES_OPTION,
				[
					123 => [
						'id'           => '123',
						'availability' => 'out_of_stock',
					],
				],
				false
			);
		}

		try {
			WC_Stripe_Agentic_Commerce_Inventory_Tracker::schedule_pending_archive_flush();

			$this->assertSame(
				$expect_schedule,
				as_has_scheduled_action( WC_Stripe_Agentic_Commerce_Inventory_Tracker::ARCHIVE_SCHEDULED_ACTION )
			);
		} finally {
			as_unschedule_all_actions( WC_Stripe_Agentic_Commerce_Inventory_Tracker::ARCHIVE_SCHEDULED_ACTION );
		}
	}

	/**
	 * Data provider for `test_schedule_pending_archive_flush`.
	 *
	 * @return array
	 */
	public function provide_pending_archive_flush_cases(): array {
		return [
			'pending rows' => [
				'has_pending'     => true,
				'expect_schedule' => true,
			],
			'no rows'      => [
				'has_pending'     => false,
				'expect_schedule' => false,
			],
		];
	}

	// -------------------------------------------------------------------------
	// maybe_track_product_archive
	// -------------------------------------------------------------------------

	/**
	 * Test that maybe_track_product_archive tracks a product.
	 *
	 * @return void
	 */
	public function test_maybe_track_product_archive_tracks_product() {
		$product = $this->create_simple_product_with_stock( 5 );

		$this->sut->maybe_track_product_archive( $product->get_id() );

		$pending = get_option( WC_Stripe_Agentic_Commerce_Inventory_Tracker::PENDING_ARCHIVES_OPTION, [] );
		$this->assertArrayHasKey( $product->get_id(), $pending );
	}

	/**
	 * Test that maybe_track_product_archive ignores non-product post types.
	 *
	 * @return void
	 */
	public function test_maybe_track_product_archive_ignores_non_products() {
		$page_id = $this->factory()->post->create( [ 'post_type' => 'page' ] );

		$this->sut->maybe_track_product_archive( $page_id );

		$pending = get_option( WC_Stripe_Agentic_Commerce_Inventory_Tracker::PENDING_ARCHIVES_OPTION, [] );
		$this->assertEmpty( $pending );
	}

	/**
	 * Test that maybe_track_product_archive tracks a product variation.
	 *
	 * @return void
	 */
	public function test_maybe_track_product_archive_tracks_variation() {
		$parent = new \WC_Product_Variable();
		$parent->set_name( 'Variable Product' );
		$parent->set_status( 'publish' );
		$parent->set_regular_price( '29.99' );
		$parent->save();

		$variation = new \WC_Product_Variation();
		$variation->set_parent_id( $parent->get_id() );
		$variation->set_regular_price( '29.99' );
		$variation->set_manage_stock( true );
		$variation->set_stock_quantity( 5 );
		$variation->save();

		$this->sut->maybe_track_product_archive( $variation->get_id() );

		$pending = get_option( WC_Stripe_Agentic_Commerce_Inventory_Tracker::PENDING_ARCHIVES_OPTION, [] );
		$this->assertArrayHasKey( $variation->get_id(), $pending );
		$this->assertEquals( 'true', $pending[ $variation->get_id() ]['delete'] );
	}

	// -------------------------------------------------------------------------
	// maybe_cancel_pending_archive
	// -------------------------------------------------------------------------

	/**
	 * Test that restoring a trashed product removes it from the pending archives queue.
	 *
	 * @return void
	 */
	public function test_maybe_cancel_pending_archive_removes_product() {
		$product = $this->create_simple_product_with_stock( 5 );
		$this->sut->track_product_archive( $product );

		$pending = get_option( WC_Stripe_Agentic_Commerce_Inventory_Tracker::PENDING_ARCHIVES_OPTION, [] );
		$this->assertArrayHasKey( $product->get_id(), $pending );

		$this->sut->maybe_cancel_pending_archive( $product->get_id() );

		$after = get_option( WC_Stripe_Agentic_Commerce_Inventory_Tracker::PENDING_ARCHIVES_OPTION, [] );
		$this->assertArrayNotHasKey( $product->get_id(), $after );
	}

	/**
	 * Test that restoring a product preserves other pending archives.
	 *
	 * @return void
	 */
	public function test_maybe_cancel_pending_archive_preserves_other_entries() {
		$product_a = $this->create_simple_product_with_stock( 5 );
		$product_b = $this->create_simple_product_with_stock( 10 );

		$this->sut->track_product_archive( $product_a );
		$this->sut->track_product_archive( $product_b );

		$this->sut->maybe_cancel_pending_archive( $product_a->get_id() );

		$after = get_option( WC_Stripe_Agentic_Commerce_Inventory_Tracker::PENDING_ARCHIVES_OPTION, [] );
		$this->assertArrayNotHasKey( $product_a->get_id(), $after );
		$this->assertArrayHasKey( $product_b->get_id(), $after );
	}

	/**
	 * Test that maybe_cancel_pending_archive ignores non-product post types.
	 *
	 * @return void
	 */
	public function test_maybe_cancel_pending_archive_ignores_non_products() {
		$page_id = $this->factory()->post->create( [ 'post_type' => 'page' ] );

		// No error should occur even with no pending archives.
		$this->sut->maybe_cancel_pending_archive( $page_id );

		$pending = get_option( WC_Stripe_Agentic_Commerce_Inventory_Tracker::PENDING_ARCHIVES_OPTION, [] );
		$this->assertEmpty( $pending );
	}

	// -------------------------------------------------------------------------
	// track_stock_change
	// -------------------------------------------------------------------------

	/**
	 * Data provider for stock quantity scenarios.
	 *
	 * @return array
	 */
	public function stock_quantity_provider(): array {
		return [
			'positive quantity' => [ 10 ],
			'zero quantity'     => [ 0 ],
		];
	}

	/**
	 * Test that a stock change is stored in the pending updates option.
	 *
	 * @dataProvider stock_quantity_provider
	 * @param int $quantity Stock quantity to test.
	 * @return void
	 */
	public function test_track_stock_change_stores_pending_update( int $quantity ) {
		$product = $this->create_simple_product_with_stock( $quantity );

		$this->sut->track_stock_change( $product );

		$pending = get_option( WC_Stripe_Agentic_Commerce_Inventory_Tracker::PENDING_UPDATES_OPTION, [] );

		$this->assertArrayHasKey( $product->get_id(), $pending );
		$this->assertEquals( $product->get_id(), $pending[ $product->get_id() ]['sku_id'] );
		$this->assertEquals( $quantity, $pending[ $product->get_id() ]['quantity'] );
		$this->assertArrayHasKey( 'timestamp', $pending[ $product->get_id() ] );
	}

	/**
	 * Test that multiple stock changes are batched into a single option.
	 *
	 * @return void
	 */
	public function test_track_stock_change_batches_multiple_products() {
		$product_a = $this->create_simple_product_with_stock( 5 );
		$product_b = $this->create_simple_product_with_stock( 20 );

		$this->sut->track_stock_change( $product_a );
		$this->sut->track_stock_change( $product_b );

		$pending = get_option( WC_Stripe_Agentic_Commerce_Inventory_Tracker::PENDING_UPDATES_OPTION, [] );

		$this->assertCount( 2, $pending );
		$this->assertArrayHasKey( $product_a->get_id(), $pending );
		$this->assertArrayHasKey( $product_b->get_id(), $pending );
	}

	/**
	 * Test that a repeated change for the same product overwrites the previous entry.
	 *
	 * @return void
	 */
	public function test_track_stock_change_overwrites_earlier_update_for_same_product() {
		$product = $this->create_simple_product_with_stock( 10 );

		$this->sut->track_stock_change( $product );

		// Simulate a second stock change for the same product.
		$product->set_stock_quantity( 3 );
		$product->save();
		$this->sut->track_stock_change( $product );

		$pending = get_option( WC_Stripe_Agentic_Commerce_Inventory_Tracker::PENDING_UPDATES_OPTION, [] );

		$this->assertCount( 1, $pending );
		$this->assertEquals( 3, $pending[ $product->get_id() ]['quantity'] );
	}

	/**
	 * Test that `track_stock_change` skips products an adapter excluded via
	 * `wc_stripe_agentic_commerce_should_sync_product`. Guards the contract that
	 * a product excluded from the catalog must not generate inventory deltas
	 * either — otherwise Stripe would receive stock updates for SKUs it doesn't
	 * know about.
	 *
	 * @return void
	 */
	public function test_track_stock_change_skips_excluded_product() {
		$product  = $this->create_simple_product_with_stock( 10 );
		$callback = static fn( $sync, $candidate ) => $candidate->get_id() !== $product->get_id();
		add_filter( 'wc_stripe_agentic_commerce_should_sync_product', $callback, 10, 2 );

		try {
			$this->sut->track_stock_change( $product );

			$this->assertSame( [], get_option( WC_Stripe_Agentic_Commerce_Inventory_Tracker::PENDING_UPDATES_OPTION, [] ) );
		} finally {
			remove_filter( 'wc_stripe_agentic_commerce_should_sync_product', $callback, 10 );
		}
	}

	/**
	 * Test that `track_stock_change` evicts a previously-queued stock update for
	 * a product whose visibility just flipped to excluded. Without this, the
	 * stale entry would still flush to Stripe on the next batch — defeating
	 * the new exclusion contract for any product queued before the merchant
	 * hid it.
	 *
	 * @return void
	 */
	public function test_track_stock_change_evicts_stale_entry_when_filter_now_excludes() {
		$product = $this->create_simple_product_with_stock( 10 );

		// Queue the update while the filter still allows it.
		$this->sut->track_stock_change( $product );
		$this->assertArrayHasKey( $product->get_id(), get_option( WC_Stripe_Agentic_Commerce_Inventory_Tracker::PENDING_UPDATES_OPTION, [] ) );

		// Flip the filter to exclude this product, then trigger another stock change.
		$callback = static fn( $sync, $candidate ) => $candidate->get_id() !== $product->get_id();
		add_filter( 'wc_stripe_agentic_commerce_should_sync_product', $callback, 10, 2 );

		try {
			$this->sut->track_stock_change( $product );

			$this->assertSame( [], get_option( WC_Stripe_Agentic_Commerce_Inventory_Tracker::PENDING_UPDATES_OPTION, [] ) );
		} finally {
			remove_filter( 'wc_stripe_agentic_commerce_should_sync_product', $callback, 10 );
		}
	}

	/**
	 * Test that no new entries are added once the MAX_PENDING_UPDATES threshold is reached.
	 *
	 * @return void
	 */
	public function test_track_stock_change_stops_accumulating_at_threshold() {
		$max = WC_Stripe_Agentic_Commerce_Inventory_Tracker::MAX_PENDING_UPDATES;
		// Create the product first so we know its real DB ID before building the pre-fill.
		// This prevents the product's auto-increment ID from coinciding with a pre-filled key,
		// which would make assertArrayNotHasKey fail for the wrong reason.
		$extra_product = $this->create_simple_product_with_stock( 99 );
		$product_id    = $extra_product->get_id();

		// Pre-fill with MAX_PENDING_UPDATES entries, deliberately skipping the extra product's ID.
		$pending       = [];
		$pending_count = 0;
		$i             = 1;
		while ( $pending_count < $max ) {
			if ( $i !== $product_id ) {
				$pending[ $i ] = [
					'sku_id'    => $i,
					'quantity'  => $i,
					'timestamp' => time(),
				];
				++$pending_count;
			}
			++$i;
		}
		update_option( WC_Stripe_Agentic_Commerce_Inventory_Tracker::PENDING_UPDATES_OPTION, $pending );

		$this->sut->track_stock_change( $extra_product );

		$after = get_option( WC_Stripe_Agentic_Commerce_Inventory_Tracker::PENDING_UPDATES_OPTION, [] );

		// Should still be exactly MAX_PENDING_UPDATES, not MAX + 1.
		$this->assertCount( $max, $after );
		$this->assertArrayNotHasKey( $product_id, $after );
	}

	// -------------------------------------------------------------------------
	// generate_inventory_feed
	// -------------------------------------------------------------------------

	/**
	 * Test generate_inventory_feed returns null when there are no pending updates.
	 *
	 * @return void
	 */
	public function test_generate_inventory_feed_returns_null_when_no_pending() {
		$result = $this->sut->generate_inventory_feed();
		$this->assertNull( $result );
	}

	/**
	 * Test generate_inventory_feed returns a finalized feed with correct columns.
	 *
	 * @return void
	 */
	public function test_generate_inventory_feed_returns_finalized_feed() {
		$product = $this->create_simple_product_with_stock( 7 );
		$this->sut->track_stock_change( $product );

		$feed = $this->sut->generate_inventory_feed();

		$this->assertInstanceOf( WC_Stripe_Agentic_Commerce_Csv_Feed::class, $feed );
		$this->assertNotNull( $feed->get_file_path() );
		$this->assertFileExists( $feed->get_file_path() );

		wp_delete_file( $feed->get_file_path() );
	}

	/**
	 * Test generate_inventory_feed CSV contains correct sku_id and quantity columns.
	 *
	 * @return void
	 */
	public function test_generate_inventory_feed_csv_content() {
		$product = $this->create_simple_product_with_stock( 15 );
		$this->sut->track_stock_change( $product );

		$feed      = $this->sut->generate_inventory_feed();
		$file_path = $feed->get_file_path();
		$content   = file_get_contents( $file_path );
		$lines     = array_filter( explode( "\n", trim( $content ) ) );

		// Header row + at least one data row.
		$this->assertGreaterThanOrEqual( 2, count( $lines ) );

		$header_cols = str_getcsv( array_shift( $lines ) );
		$this->assertContains( 'sku_id', $header_cols );
		$this->assertContains( 'inventory_quantity', $header_cols );

		// Verify data row contains the expected product ID and quantity.
		$data_row = str_getcsv( reset( $lines ) );
		$row      = array_combine( $header_cols, $data_row );

		$this->assertEquals( (string) $product->get_id(), $row['sku_id'] );
		$this->assertEquals( '15', $row['inventory_quantity'] );

		wp_delete_file( $file_path );
	}

	/**
	 * Test generate_inventory_feed CSV includes all pending products.
	 *
	 * @return void
	 */
	public function test_generate_inventory_feed_includes_all_pending_products() {
		$product_a = $this->create_simple_product_with_stock( 3 );
		$product_b = $this->create_simple_product_with_stock( 8 );
		$product_c = $this->create_simple_product_with_stock( 0 );

		$this->sut->track_stock_change( $product_a );
		$this->sut->track_stock_change( $product_b );
		$this->sut->track_stock_change( $product_c );

		$feed      = $this->sut->generate_inventory_feed();
		$file_path = $feed->get_file_path();
		$content   = file_get_contents( $file_path );
		$lines     = array_values( array_filter( explode( "\n", trim( $content ) ) ) );

		// Header + 3 data rows.
		$this->assertCount( 4, $lines );

		wp_delete_file( $file_path );
	}

	// -------------------------------------------------------------------------
	// sync_inventory
	// -------------------------------------------------------------------------

	/**
	 * Test sync_inventory skips when the developer feature flag is disabled.
	 *
	 * @return void
	 */
	public function test_sync_inventory_skips_when_feature_disabled() {
		add_filter( 'wc_stripe_is_agentic_commerce_enabled', '__return_false' );

		$product = $this->create_simple_product_with_stock( 5 );
		$this->sut->track_stock_change( $product );

		// Ensure the pending updates survive (i.e. sync did nothing).
		$this->sut->sync_inventory();

		$pending = get_option( WC_Stripe_Agentic_Commerce_Inventory_Tracker::PENDING_UPDATES_OPTION, [] );
		$this->assertNotEmpty( $pending );
	}

	/**
	 * Test sync_inventory skips (retaining pending updates) until onboarding is
	 * complete — merchant toggle on but no webhook secret saved.
	 *
	 * @return void
	 */
	public function test_sync_inventory_skips_when_onboarding_incomplete() {
		add_filter( 'wc_stripe_is_agentic_commerce_enabled', '__return_true' );
		update_option( WC_Stripe_Agentic_Commerce_Integration::ENABLED_OPTION, 'yes' );
		WC_Stripe_API::set_secret_key( 'sk_test_fake' );

		$product = $this->create_simple_product_with_stock( 5 );
		$this->sut->track_stock_change( $product );

		$uploaded = false;
		add_filter(
			'wc_stripe_agentic_commerce_files_api_pre_request',
			function () use ( &$uploaded ) {
				$uploaded = true;
				return [ 'id' => 'file_test_123' ];
			}
		);

		$this->sut->sync_inventory();

		$this->assertFalse( $uploaded, 'No upload may happen before the webhook secret is saved.' );
		$pending = get_option( WC_Stripe_Agentic_Commerce_Inventory_Tracker::PENDING_UPDATES_OPTION, [] );
		$this->assertNotEmpty( $pending, 'Pending updates are retained for the post-onboarding sync.' );
	}

	/**
	 * Test sync_inventory skips when there are no pending updates.
	 *
	 * @return void
	 */
	public function test_sync_inventory_skips_when_no_pending() {
		$this->complete_onboarding();

		// Should complete without error.
		$this->sut->sync_inventory();

		// Pending option remains empty.
		$pending = get_option( WC_Stripe_Agentic_Commerce_Inventory_Tracker::PENDING_UPDATES_OPTION, [] );
		$this->assertEmpty( $pending );
	}

	/**
	 * Test sync_inventory clears pending updates when threshold is exceeded.
	 *
	 * @return void
	 */
	public function test_sync_inventory_clears_pending_when_threshold_exceeded() {
		$this->complete_onboarding();

		$max     = WC_Stripe_Agentic_Commerce_Inventory_Tracker::MAX_PENDING_UPDATES;
		$pending = [];
		for ( $i = 1; $i <= $max; $i++ ) {
			$pending[ $i ] = [
				'sku_id'    => $i,
				'quantity'  => $i,
				'timestamp' => time(),
			];
		}
		update_option( WC_Stripe_Agentic_Commerce_Inventory_Tracker::PENDING_UPDATES_OPTION, $pending );

		$this->sut->sync_inventory();

		$after = get_option( WC_Stripe_Agentic_Commerce_Inventory_Tracker::PENDING_UPDATES_OPTION, [] );
		$this->assertEmpty( $after );
	}

	/**
	 * Test sync_inventory clears pending updates after a successful upload.
	 *
	 * @return void
	 */
	public function test_sync_inventory_clears_pending_on_success() {
		$this->complete_onboarding();
		WC_Stripe_API::set_secret_key( 'sk_test_fake' );

		$product = $this->create_simple_product_with_stock( 5 );
		$this->sut->track_stock_change( $product );

		// Short-circuit the Files API upload.
		add_filter(
			'wc_stripe_agentic_commerce_files_api_pre_request',
			function () {
				return [ 'id' => 'file_test_123' ];
			}
		);

		// Short-circuit the ImportSet creation.
		add_filter(
			'wc_stripe_agentic_commerce_import_set_pre_request',
			function () {
				return [
					'id'     => 'impset_test_456',
					'status' => 'pending',
				];
			}
		);

		$this->sut->sync_inventory();

		$pending = get_option( WC_Stripe_Agentic_Commerce_Inventory_Tracker::PENDING_UPDATES_OPTION, [] );
		$this->assertEmpty( $pending );
	}

	/**
	 * Test sync_inventory retains pending updates when upload fails.
	 *
	 * @return void
	 */
	/**
	 * Closes the race window the event-driven eviction can't catch: a product
	 * queued for an inventory delta whose visibility filter flips to excluded
	 * during the 60-second batch window — with no follow-up stock change to
	 * trigger `track_stock_change`'s eviction. Without the flush-time re-check,
	 * the stale row would ship to Stripe anyway. Guards the contract the filter's
	 * docblock advertises ("the inventory tracker drops delta events for excluded
	 * products").
	 *
	 * @return void
	 */
	public function test_sync_inventory_prunes_entries_whose_filter_now_excludes() {
		$this->complete_onboarding();
		WC_Stripe_API::set_secret_key( 'sk_test_fake' );

		$kept_product    = $this->create_simple_product_with_stock( 5 );
		$flipped_product = $this->create_simple_product_with_stock( 9 );
		$this->sut->track_stock_change( $kept_product );
		$this->sut->track_stock_change( $flipped_product );

		// Filter flips to exclude one of the two queued products AFTER enqueue,
		// and no further event fires for it before the flush.
		$flipped_id = $flipped_product->get_id();
		$callback   = static fn( $sync, $candidate ) => $candidate->get_id() !== $flipped_id;
		add_filter( 'wc_stripe_agentic_commerce_should_sync_product', $callback, 10, 2 );

		// Capture the file path passed to the Files API request so we can read
		// the uploaded CSV content and prove what was actually sent. Asserting
		// only on the post-sync pending option wouldn't distinguish "pruned
		// before upload" from "uploaded then cleared on success".
		$uploaded_skus = null;
		add_filter(
			'wc_stripe_agentic_commerce_files_api_pre_request',
			function ( $pre, $file_path ) use ( &$uploaded_skus ) {
				$uploaded_skus = $this->read_sku_ids_from_csv( $file_path );
				return [ 'id' => 'file_test_123' ];
			},
			10,
			2
		);
		add_filter(
			'wc_stripe_agentic_commerce_import_set_pre_request',
			fn() => [
				'id'     => 'impset_test_456',
				'status' => 'pending',
			]
		);

		try {
			$this->sut->sync_inventory();
		} finally {
			remove_filter( 'wc_stripe_agentic_commerce_should_sync_product', $callback, 10 );
		}

		$this->assertNotNull( $uploaded_skus, 'A feed should have been uploaded for the kept product.' );
		$this->assertContains( (string) $kept_product->get_id(), $uploaded_skus, 'Kept product must be in the uploaded feed.' );
		$this->assertNotContains( (string) $flipped_id, $uploaded_skus, 'Pruned product must not be in the uploaded feed.' );

		$pending = get_option( WC_Stripe_Agentic_Commerce_Inventory_Tracker::PENDING_UPDATES_OPTION, [] );
		$this->assertEmpty( $pending, 'Both entries cleared post-sync — kept was uploaded, flipped was pruned.' );
	}

	/**
	 * Permanently-deleted products lose their `wc_get_product()` lookup, so the
	 * flush-time prune can't ask the filter. For inventory deltas the row is
	 * meaningless without a SKU on Stripe's side, so drop it. (Archive entries
	 * use the opposite policy — see the archive-side test.)
	 *
	 * @return void
	 */
	public function test_sync_inventory_drops_entries_for_deleted_products() {
		$this->complete_onboarding();
		WC_Stripe_API::set_secret_key( 'sk_test_fake' );

		$product    = $this->create_simple_product_with_stock( 4 );
		$product_id = $product->get_id();
		$this->sut->track_stock_change( $product );

		// Permanently delete the product without going through the archive
		// tracker — simulates an out-of-band delete (e.g. another plugin).
		wp_delete_post( $product_id, true );

		// Record whether the Files API was invoked at all. If pruning runs
		// before upload (as it should), the queue is empty and no upload
		// fires. Asserting only on the post-sync pending option wouldn't
		// distinguish that from "uploaded then cleared".
		$upload_attempts = 0;
		add_filter(
			'wc_stripe_agentic_commerce_files_api_pre_request',
			function () use ( &$upload_attempts ) {
				$upload_attempts++;
				return [ 'id' => 'file_test_123' ];
			}
		);
		add_filter(
			'wc_stripe_agentic_commerce_import_set_pre_request',
			fn() => [
				'id'     => 'impset_test_456',
				'status' => 'pending',
			]
		);

		$this->sut->sync_inventory();

		$this->assertSame( 0, $upload_attempts, 'No upload should have happened — the only pending entry references a deleted product.' );
		$pending = get_option( WC_Stripe_Agentic_Commerce_Inventory_Tracker::PENDING_UPDATES_OPTION, [] );
		$this->assertEmpty( $pending, 'Pruning should clear the stale entry from the pending option.' );
	}

	public function test_sync_inventory_retains_pending_on_failure() {
		$this->complete_onboarding();
		WC_Stripe_API::set_secret_key( 'sk_test_fake' );

		$product = $this->create_simple_product_with_stock( 5 );
		$this->sut->track_stock_change( $product );

		// Make the Files API upload throw an exception.
		add_filter(
			'wc_stripe_agentic_commerce_files_api_pre_request',
			function () {
				throw new Exception( 'Simulated upload failure' );
			}
		);

		$this->sut->sync_inventory();

		// Pending updates must be retained so the next run can retry.
		$pending = get_option( WC_Stripe_Agentic_Commerce_Inventory_Tracker::PENDING_UPDATES_OPTION, [] );
		$this->assertNotEmpty( $pending );
	}

	// -------------------------------------------------------------------------
	// Integration: full flow
	// -------------------------------------------------------------------------

	/**
	 * Test complete stock change → generate feed → upload flow.
	 *
	 * @return void
	 */
	public function test_full_flow_stock_change_to_upload() {
		$this->complete_onboarding();
		WC_Stripe_API::set_secret_key( 'sk_test_fake' );

		$product_a = $this->create_simple_product_with_stock( 10 );
		$product_b = $this->create_simple_product_with_stock( 0 );

		// Register hooks so WooCommerce stock actions are wired to track_stock_change/sync_inventory.
		$this->sut->register_hooks();

		// Simulate stock changes via WooCommerce hooks.
		do_action( 'woocommerce_product_set_stock', $product_a );
		do_action( 'woocommerce_variation_set_stock', $product_b );

		// Verify changes were tracked.
		$pending = get_option( WC_Stripe_Agentic_Commerce_Inventory_Tracker::PENDING_UPDATES_OPTION, [] );
		$this->assertCount( 2, $pending );

		// Short-circuit the network requests.
		add_filter(
			'wc_stripe_agentic_commerce_files_api_pre_request',
			function () {
				return [ 'id' => 'file_test_999' ];
			}
		);

		add_filter(
			'wc_stripe_agentic_commerce_import_set_pre_request',
			function () {
				return [
					'id'     => 'impset_test_999',
					'status' => 'pending',
				];
			}
		);

		// Trigger sync.
		do_action( WC_Stripe_Agentic_Commerce_Inventory_Tracker::SCHEDULED_ACTION );

		// Pending queue should be cleared.
		$after = get_option( WC_Stripe_Agentic_Commerce_Inventory_Tracker::PENDING_UPDATES_OPTION, [] );
		$this->assertEmpty( $after );
	}

	// -------------------------------------------------------------------------
	// track_product_archive
	// -------------------------------------------------------------------------

	/**
	 * Test that a product archive is stored in the pending archives option.
	 *
	 * @return void
	 */
	public function test_track_product_archive_stores_pending_archive() {
		$product = $this->create_simple_product_with_stock( 5 );

		$this->sut->track_product_archive( $product );

		$pending = get_option( WC_Stripe_Agentic_Commerce_Inventory_Tracker::PENDING_ARCHIVES_OPTION, [] );

		$this->assertArrayHasKey( $product->get_id(), $pending );
		$this->assertEquals( (string) $product->get_id(), $pending[ $product->get_id() ]['id'] );
		$this->assertEquals( 'true', $pending[ $product->get_id() ]['delete'] );
		$this->assertArrayHasKey( 'timestamp', $pending[ $product->get_id() ] );
	}

	/**
	 * A removal for an excluded product still queues: a `delete=true` row is
	 * idempotent, and bailing on eligibility would mean exclude-then-trash
	 * inside one resync window never lands a removal on Stripe at all.
	 *
	 * @return void
	 */
	public function test_track_product_archive_queues_delete_for_excluded_product() {
		$product  = $this->create_simple_product_with_stock( 3 );
		$callback = static fn( $sync, $candidate ) => $candidate->get_id() !== $product->get_id();
		add_filter( 'wc_stripe_agentic_commerce_should_sync_product', $callback, 10, 2 );

		try {
			$this->sut->track_product_archive( $product );

			$pending = get_option( WC_Stripe_Agentic_Commerce_Inventory_Tracker::PENDING_ARCHIVES_OPTION, [] );
			$this->assertArrayHasKey( $product->get_id(), $pending );
			$this->assertEquals( 'true', $pending[ $product->get_id() ]['delete'] );
		} finally {
			remove_filter( 'wc_stripe_agentic_commerce_should_sync_product', $callback, 10 );
		}
	}

	/**
	 * A removal event for a product whose visibility flipped to excluded evicts
	 * its stale inventory delta (that data must not flush) but keeps the
	 * archive queue populated with the removal itself.
	 *
	 * @return void
	 */
	public function test_track_product_archive_evicts_stale_inventory_when_filter_now_excludes() {
		$product = $this->create_simple_product_with_stock( 7 );

		// Seed the inventory queue while the filter still allows it.
		$this->sut->track_stock_change( $product );
		$this->assertArrayHasKey( $product->get_id(), get_option( WC_Stripe_Agentic_Commerce_Inventory_Tracker::PENDING_UPDATES_OPTION, [] ) );

		// Flip the filter, then trigger an archive event.
		$callback = static fn( $sync, $candidate ) => $candidate->get_id() !== $product->get_id();
		add_filter( 'wc_stripe_agentic_commerce_should_sync_product', $callback, 10, 2 );

		try {
			$this->sut->track_product_archive( $product );

			$this->assertSame( [], get_option( WC_Stripe_Agentic_Commerce_Inventory_Tracker::PENDING_UPDATES_OPTION, [] ) );
			$this->assertArrayHasKey( $product->get_id(), get_option( WC_Stripe_Agentic_Commerce_Inventory_Tracker::PENDING_ARCHIVES_OPTION, [] ) );
		} finally {
			remove_filter( 'wc_stripe_agentic_commerce_should_sync_product', $callback, 10 );
		}
	}

	/**
	 * Test that tracking an archive removes the product from pending inventory updates.
	 *
	 * @return void
	 */
	public function test_track_product_archive_removes_from_pending_inventory() {
		$product = $this->create_simple_product_with_stock( 10 );

		// First track a stock change, then archive the product.
		$this->sut->track_stock_change( $product );

		$inventory_before = get_option( WC_Stripe_Agentic_Commerce_Inventory_Tracker::PENDING_UPDATES_OPTION, [] );
		$this->assertArrayHasKey( $product->get_id(), $inventory_before );

		$this->sut->track_product_archive( $product );

		$inventory_after = get_option( WC_Stripe_Agentic_Commerce_Inventory_Tracker::PENDING_UPDATES_OPTION, [] );
		$this->assertArrayNotHasKey( $product->get_id(), $inventory_after );
	}

	/**
	 * Test that multiple archives are batched into a single option.
	 *
	 * @return void
	 */
	public function test_track_product_archive_batches_multiple_products() {
		$product_a = $this->create_simple_product_with_stock( 5 );
		$product_b = $this->create_simple_product_with_stock( 10 );

		$this->sut->track_product_archive( $product_a );
		$this->sut->track_product_archive( $product_b );

		$pending = get_option( WC_Stripe_Agentic_Commerce_Inventory_Tracker::PENDING_ARCHIVES_OPTION, [] );

		$this->assertCount( 2, $pending );
		$this->assertArrayHasKey( $product_a->get_id(), $pending );
		$this->assertArrayHasKey( $product_b->get_id(), $pending );
	}

	/**
	 * A removal dropped at the cap would be lost for good, because the full
	 * catalog sync cannot emit delete rows for products that left its query.
	 *
	 * @return void
	 */
	public function test_track_product_archive_retains_removals_past_threshold() {
		$max           = WC_Stripe_Agentic_Commerce_Inventory_Tracker::MAX_PENDING_UPDATES;
		$extra_product = $this->create_simple_product_with_stock( 1 );
		$product_id    = $extra_product->get_id();

		$pending       = [];
		$pending_count = 0;
		$i             = 1;
		while ( $pending_count < $max ) {
			if ( $i !== $product_id ) {
				$pending[ $i ] = [
					'id'        => (string) $i,
					'timestamp' => time(),
				];
				++$pending_count;
			}
			++$i;
		}
		update_option( WC_Stripe_Agentic_Commerce_Inventory_Tracker::PENDING_ARCHIVES_OPTION, $pending );

		$this->sut->track_product_archive( $extra_product );

		$after = get_option( WC_Stripe_Agentic_Commerce_Inventory_Tracker::PENDING_ARCHIVES_OPTION, [] );

		$this->assertCount( $max + 1, $after );
		$this->assertArrayHasKey( $product_id, $after );
	}

	// -------------------------------------------------------------------------
	// generate_archive_feed
	// -------------------------------------------------------------------------

	/**
	 * Test generate_archive_feed returns null when there are no pending archives.
	 *
	 * @return void
	 */
	public function test_generate_archive_feed_returns_null_when_no_pending() {
		$result = $this->sut->generate_archive_feed();
		$this->assertNull( $result );
	}

	/**
	 * Test generate_archive_feed returns a finalized feed.
	 *
	 * @return void
	 */
	public function test_generate_archive_feed_returns_finalized_feed() {
		$product = $this->create_simple_product_with_stock( 5 );
		$this->sut->track_product_archive( $product );

		$feed = $this->sut->generate_archive_feed();

		$this->assertInstanceOf( WC_Stripe_Agentic_Commerce_Csv_Feed::class, $feed );
		$this->assertNotNull( $feed->get_file_path() );
		$this->assertFileExists( $feed->get_file_path() );

		wp_delete_file( $feed->get_file_path() );
	}

	/**
	 * Test generate_archive_feed CSV carries the id and a `delete=true` flag.
	 *
	 * @return void
	 */
	public function test_generate_archive_feed_csv_content() {
		$product = $this->create_simple_product_with_stock( 5 );
		$product->set_regular_price( '19.99' );
		$product->save();
		$this->sut->track_product_archive( $product );
		$pending = get_option( WC_Stripe_Agentic_Commerce_Inventory_Tracker::PENDING_ARCHIVES_OPTION );
		// Simulate a full row left queued by an older version.
		$pending[ $product->get_id() ] += array_fill_keys( WC_Stripe_Agentic_Commerce_Feed_Schema::get_csv_headers(), 'private catalog data' );
		update_option( WC_Stripe_Agentic_Commerce_Inventory_Tracker::PENDING_ARCHIVES_OPTION, $pending );

		$feed      = $this->sut->generate_archive_feed();
		$file_path = $feed->get_file_path();
		$content   = file_get_contents( $file_path );
		$lines     = array_filter( explode( "\n", trim( $content ) ) );

		// Header row + at least one data row.
		$this->assertGreaterThanOrEqual( 2, count( $lines ) );

		$header_cols = str_getcsv( array_shift( $lines ) );

		// Archive feed should use all schema columns.
		$expected_headers = WC_Stripe_Agentic_Commerce_Feed_Schema::get_csv_headers();
		$this->assertEquals( $expected_headers, $header_cols );

		// Verify the data row is a removal: Stripe reads only id + delete.
		$data_row = str_getcsv( reset( $lines ) );
		$row      = array_combine( $header_cols, $data_row );

		$this->assertEquals( (string) $product->get_id(), $row['id'] );
		$this->assertEquals( 'true', $row['delete'] );
		$this->assertEmpty( $row['title'] );
		$this->assertEmpty( $row['price'] );
		$this->assertSame( [ 'id', 'delete' ], array_keys( array_filter( $row, static fn( $value ) => '' !== $value ) ) );

		wp_delete_file( $file_path );
	}

	/**
	 * Test generate_archive_feed includes all pending products.
	 *
	 * @return void
	 */
	public function test_generate_archive_feed_includes_all_pending_products() {
		$product_a = $this->create_simple_product_with_stock( 3 );
		$product_b = $this->create_simple_product_with_stock( 8 );

		$this->sut->track_product_archive( $product_a );
		$this->sut->track_product_archive( $product_b );

		$feed      = $this->sut->generate_archive_feed();
		$file_path = $feed->get_file_path();
		$content   = file_get_contents( $file_path );
		$lines     = array_values( array_filter( explode( "\n", trim( $content ) ) ) );

		// Header + 2 data rows.
		$this->assertCount( 3, $lines );

		wp_delete_file( $file_path );
	}

	// -------------------------------------------------------------------------
	// sync_archives
	// -------------------------------------------------------------------------

	/**
	 * Test sync_archives skips when feature flag is disabled.
	 *
	 * @return void
	 */
	public function test_sync_archives_skips_when_feature_disabled() {
		// Explicitly disable the feature flag to verify the skip behavior.
		add_filter( 'wc_stripe_is_agentic_commerce_enabled', '__return_false' );

		$product = $this->create_simple_product_with_stock( 5 );
		$this->sut->track_product_archive( $product );

		$this->sut->sync_archives();

		$pending = get_option( WC_Stripe_Agentic_Commerce_Inventory_Tracker::PENDING_ARCHIVES_OPTION, [] );
		$this->assertNotEmpty( $pending );
	}

	/**
	 * Test sync_archives skips (retaining pending archives) until onboarding is
	 * complete — merchant toggle on but no webhook secret saved.
	 *
	 * @return void
	 */
	public function test_sync_archives_skips_when_onboarding_incomplete() {
		add_filter( 'wc_stripe_is_agentic_commerce_enabled', '__return_true' );
		update_option( WC_Stripe_Agentic_Commerce_Integration::ENABLED_OPTION, 'yes' );
		WC_Stripe_API::set_secret_key( 'sk_test_fake' );

		$product = $this->create_simple_product_with_stock( 5 );
		$this->sut->track_product_archive( $product );

		$uploaded = false;
		add_filter(
			'wc_stripe_agentic_commerce_files_api_pre_request',
			function () use ( &$uploaded ) {
				$uploaded = true;
				return [ 'id' => 'file_test_123' ];
			}
		);

		$this->sut->sync_archives();

		$this->assertFalse( $uploaded, 'No upload may happen before the webhook secret is saved.' );
		$pending = get_option( WC_Stripe_Agentic_Commerce_Inventory_Tracker::PENDING_ARCHIVES_OPTION, [] );
		$this->assertNotEmpty( $pending, 'Pending archives are retained for the post-onboarding sync.' );
	}

	/**
	 * Test sync_archives skips when there are no pending archives.
	 *
	 * @return void
	 */
	public function test_sync_archives_skips_when_no_pending() {
		$this->complete_onboarding();

		$this->sut->sync_archives();

		$pending = get_option( WC_Stripe_Agentic_Commerce_Inventory_Tracker::PENDING_ARCHIVES_OPTION, [] );
		$this->assertEmpty( $pending );
	}

	/**
	 * Test sync_archives clears pending archives when threshold is exceeded.
	 *
	 * @return void
	 */
	public function test_sync_archives_flushes_full_queue_at_threshold() {
		$this->complete_onboarding();
		WC_Stripe_API::set_secret_key( 'sk_test_fake' );

		$max     = WC_Stripe_Agentic_Commerce_Inventory_Tracker::MAX_PENDING_UPDATES;
		$pending = [];
		for ( $i = 1; $i <= $max; $i++ ) {
			$pending[ $i ] = [
				'id'        => (string) $i,
				'delete'    => 'true',
				'timestamp' => time(),
			];
		}
		update_option( WC_Stripe_Agentic_Commerce_Inventory_Tracker::PENDING_ARCHIVES_OPTION, $pending );

		$uploaded = false;
		add_filter(
			'wc_stripe_agentic_commerce_files_api_pre_request',
			function () use ( &$uploaded ) {
				$uploaded = true;
				return [ 'id' => 'file_test_123' ];
			}
		);
		add_filter(
			'wc_stripe_agentic_commerce_import_set_pre_request',
			fn() => [
				'id'     => 'impset_test_456',
				'status' => 'pending',
			]
		);

		$this->sut->sync_archives();

		// A full queue must upload, not defer: the full catalog sync cannot
		// delete products that already left the feed query, so dropping the
		// queue here would permanently orphan those entries on Stripe.
		$this->assertTrue( $uploaded );
		$this->assertEmpty( get_option( WC_Stripe_Agentic_Commerce_Inventory_Tracker::PENDING_ARCHIVES_OPTION, [] ) );
	}

	/**
	 * Test sync_archives clears pending archives after a successful upload.
	 *
	 * @return void
	 */
	public function test_sync_archives_clears_pending_on_success() {
		$this->complete_onboarding();
		WC_Stripe_API::set_secret_key( 'sk_test_fake' );

		$product = $this->create_simple_product_with_stock( 5 );
		$this->sut->track_product_archive( $product );
		wp_trash_post( $product->get_id() );

		// Short-circuit the Files API upload.
		$uploaded = false;
		add_filter(
			'wc_stripe_agentic_commerce_files_api_pre_request',
			function () use ( &$uploaded ) {
				$uploaded = true;
				return [ 'id' => 'file_test_arc_123' ];
			}
		);

		$mock_successful_response_filter = function ( $pre, $args, $url ) {
			if ( false !== strpos( $url, 'import_sets' ) ) {
				return [
					'response' => [ 'code' => 200 ],
					'body'     => wp_json_encode(
						[
							'id'     => 'impset_test_arc_456',
							'status' => 'pending',
						]
					),
				];
			}
			return $pre;
		};

		// Short-circuit the ImportSet creation.
		add_filter( 'pre_http_request', $mock_successful_response_filter, 10, 3 );

		try {
			$this->sut->sync_archives();

			$this->assertTrue( $uploaded );
			$pending = get_option( WC_Stripe_Agentic_Commerce_Inventory_Tracker::PENDING_ARCHIVES_OPTION, [] );
			$this->assertEmpty( $pending );
		} finally {
			remove_filter( 'pre_http_request', $mock_successful_response_filter );
		}
	}

	/**
	 * Test sync_archives retains pending archives when upload fails.
	 *
	 * @return void
	 */
	/**
	 * Unlike the inventory side, an archive entry ships even when the filter has
	 * since flipped to excluded: it is a `delete=true` removal signal, and an
	 * excluded product is exactly one that should not stay on Stripe.
	 *
	 * @return void
	 */
	public function test_sync_archives_ships_entries_even_when_filter_now_excludes() {
		$this->complete_onboarding();
		WC_Stripe_API::set_secret_key( 'sk_test_fake' );

		$kept_product    = $this->create_simple_product_with_stock( 3 );
		$flipped_product = $this->create_simple_product_with_stock( 7 );
		$this->sut->track_product_archive( $kept_product );
		$this->sut->track_product_archive( $flipped_product );
		wp_trash_post( $kept_product->get_id() );
		wp_trash_post( $flipped_product->get_id() );

		$flipped_id = $flipped_product->get_id();
		$callback   = static fn( $sync, $candidate ) => $candidate->get_id() !== $flipped_id;
		add_filter( 'wc_stripe_agentic_commerce_should_sync_product', $callback, 10, 2 );

		$uploaded_ids = null;
		add_filter(
			'wc_stripe_agentic_commerce_files_api_pre_request',
			function ( $pre, $file_path ) use ( &$uploaded_ids ) {
				$uploaded_ids = $this->read_column_from_csv( $file_path, 'id' );
				return [ 'id' => 'file_test_123' ];
			},
			10,
			2
		);
		add_filter(
			'wc_stripe_agentic_commerce_import_set_pre_request',
			fn() => [
				'id'     => 'impset_test_456',
				'status' => 'pending',
			]
		);

		try {
			$this->sut->sync_archives();
		} finally {
			remove_filter( 'wc_stripe_agentic_commerce_should_sync_product', $callback, 10 );
		}

		$this->assertNotNull( $uploaded_ids, 'A feed should have been uploaded.' );
		$this->assertContains( (string) $kept_product->get_id(), $uploaded_ids, 'Kept archive must be in the uploaded feed.' );
		$this->assertContains( (string) $flipped_id, $uploaded_ids, 'The removal for the now-excluded product must still ship.' );

		$pending = get_option( WC_Stripe_Agentic_Commerce_Inventory_Tracker::PENDING_ARCHIVES_OPTION, [] );
		$this->assertEmpty( $pending, 'Both entries cleared post-sync after upload.' );
	}

	/**
	 * Opposite policy from the inventory path: when an archive entry is queued
	 * and the product is then permanently deleted, the feed id was already
	 * captured at archive time and Stripe still has the product in its catalog,
	 * so the `delete=true` row must ship.
	 *
	 * @return void
	 */
	public function test_sync_archives_keeps_entries_for_deleted_products() {
		$this->complete_onboarding();
		WC_Stripe_API::set_secret_key( 'sk_test_fake' );

		$product = $this->create_simple_product_with_stock( 2 );
		$this->sut->track_product_archive( $product );
		$archived_id = $product->get_id();

		// Permanently delete after the archive row was captured.
		wp_delete_post( $archived_id, true );

		$uploaded_ids = null;
		add_filter(
			'wc_stripe_agentic_commerce_files_api_pre_request',
			function ( $pre, $file_path ) use ( &$uploaded_ids ) {
				$uploaded_ids = $this->read_column_from_csv( $file_path, 'id' );
				return [ 'id' => 'file_test_123' ];
			},
			10,
			2
		);
		add_filter(
			'wc_stripe_agentic_commerce_import_set_pre_request',
			fn() => [
				'id'     => 'impset_test_456',
				'status' => 'pending',
			]
		);

		$this->sut->sync_archives();

		// The mapped row was captured at archive time, so the upload must still
		// fire and include the now-deleted product — keep-vs-drop semantics
		// can't be inferred from the post-sync empty option alone.
		$this->assertNotNull( $uploaded_ids, 'Upload should fire even though the product no longer resolves.' );
		$this->assertContains( (string) $archived_id, $uploaded_ids, 'The archived row must be shipped despite the permanent delete.' );

		$pending = get_option( WC_Stripe_Agentic_Commerce_Inventory_Tracker::PENDING_ARCHIVES_OPTION, [] );
		$this->assertEmpty( $pending, 'Upload completed, pending list cleared on success.' );
	}

	/**
	 * A product excluded by the filter and then permanently deleted still ships
	 * its `delete=true` row: the removal is the exact outcome the exclusion
	 * wanted, and it is the only signal that pulls the product off Stripe.
	 *
	 * Sequence: included → archived (row queued) → excluded → delete-time
	 * archive event → permanently deleted → flush.
	 *
	 * @return void
	 */
	public function test_sync_archives_ships_excluded_product_after_permanent_delete() {
		$this->complete_onboarding();
		WC_Stripe_API::set_secret_key( 'sk_test_fake' );

		$product = $this->create_simple_product_with_stock( 4 );
		$id      = $product->get_id();

		// Archive row queued while the product is still allowed through.
		$this->sut->track_product_archive( $product );
		$this->assertArrayHasKey( $id, get_option( WC_Stripe_Agentic_Commerce_Inventory_Tracker::PENDING_ARCHIVES_OPTION, [] ) );

		// Merchant hides the product, then it fires the delete-time archive
		// event while still resolvable (mirrors before_delete_post) and is
		// permanently deleted.
		$callback = static fn( $sync, $candidate ) => $candidate->get_id() !== $id;
		add_filter( 'wc_stripe_agentic_commerce_should_sync_product', $callback, 10, 2 );

		$uploaded_ids = null;
		add_filter(
			'wc_stripe_agentic_commerce_files_api_pre_request',
			function ( $pre, $file_path ) use ( &$uploaded_ids ) {
				$uploaded_ids = $this->read_column_from_csv( $file_path, 'id' );
				return [ 'id' => 'file_test_123' ];
			},
			10,
			2
		);
		add_filter(
			'wc_stripe_agentic_commerce_import_set_pre_request',
			fn() => [
				'id'     => 'impset_test_456',
				'status' => 'pending',
			]
		);

		try {
			$this->sut->maybe_track_product_archive( $id );
			wp_delete_post( $id, true );

			$this->sut->sync_archives();
		} finally {
			remove_filter( 'wc_stripe_agentic_commerce_should_sync_product', $callback, 10 );
		}

		$this->assertNotNull( $uploaded_ids, 'The removal must upload despite the exclusion and permanent delete.' );
		$this->assertContains( (string) $id, $uploaded_ids, 'The delete row must target the removed product.' );
		$this->assertEmpty( get_option( WC_Stripe_Agentic_Commerce_Inventory_Tracker::PENDING_ARCHIVES_OPTION, [] ), 'Queue cleared after a successful flush.' );
	}

	public function test_sync_archives_retains_pending_on_failure() {
		$this->complete_onboarding();
		WC_Stripe_API::set_secret_key( 'sk_test_fake' );

		$product = $this->create_simple_product_with_stock( 5 );
		$this->sut->track_product_archive( $product );
		wp_trash_post( $product->get_id() );

		// Make the Files API upload throw an exception.
		add_filter(
			'wc_stripe_agentic_commerce_files_api_pre_request',
			function () {
				throw new Exception( 'Simulated upload failure' );
			}
		);

		$this->sut->sync_archives();

		// Pending archives must be retained so the next run can retry.
		$pending = get_option( WC_Stripe_Agentic_Commerce_Inventory_Tracker::PENDING_ARCHIVES_OPTION, [] );
		$this->assertNotEmpty( $pending );
	}

	// -------------------------------------------------------------------------
	// Helpers
	// -------------------------------------------------------------------------

	/**
	 * Put the store past every sync gate: developer feature flag on, merchant
	 * toggle on, webhook secret saved.
	 *
	 * @return void
	 */
	private function complete_onboarding(): void {
		add_filter( 'wc_stripe_is_agentic_commerce_enabled', '__return_true' );
		update_option( WC_Stripe_Agentic_Commerce_Integration::ENABLED_OPTION, 'yes' );
		update_option( WC_Stripe_Agentic_Commerce_Integration::WEBHOOK_SECRET_OPTION, 'whsec_test' );
	}

	/**
	 * Create a simple WooCommerce product with a given stock quantity.
	 *
	 * @param int $quantity Stock quantity.
	 * @return \WC_Product_Simple
	 */
	private function create_simple_product_with_stock( int $quantity ): \WC_Product_Simple {
		$product = new \WC_Product_Simple();
		$product->set_name( 'Test Product ' . wp_generate_password( 4, false ) );
		$product->set_status( 'publish' );
		$product->set_regular_price( '9.99' );
		$product->set_manage_stock( true );
		$product->set_stock_quantity( $quantity );
		$product->save();

		return $product;
	}

	/**
	 * Read the values of a single CSV column from the file at $file_path. Used
	 * by sync tests to assert exactly which product IDs reached the upload
	 * payload — `assertEmpty()` on the pending option after sync can't tell
	 * "pruned before upload" from "uploaded then cleared on success".
	 *
	 * @param string $file_path Path to the CSV file written by the feed writer.
	 * @param string $column    Header name to extract.
	 * @return string[]
	 */
	private function read_column_from_csv( string $file_path, string $column ): array {
		$content = file_get_contents( $file_path );
		$lines   = array_values( array_filter( explode( "\n", trim( $content ) ) ) );
		if ( empty( $lines ) ) {
			return [];
		}

		$headers = str_getcsv( array_shift( $lines ) );
		$idx     = array_search( $column, $headers, true );
		if ( false === $idx ) {
			return [];
		}

		$values = [];
		foreach ( $lines as $line ) {
			$row      = str_getcsv( $line );
			$values[] = $row[ $idx ] ?? '';
		}
		return $values;
	}

	/**
	 * Inventory-feed sugar around `read_column_from_csv()` — the inventory
	 * feed's identifier column is `sku_id`.
	 *
	 * @param string $file_path Path to the CSV file written by the feed writer.
	 * @return string[]
	 */
	private function read_sku_ids_from_csv( string $file_path ): array {
		return $this->read_column_from_csv( $file_path, 'sku_id' );
	}

	// -------------------------------------------------------------------------
	// handle_status_transition
	// -------------------------------------------------------------------------

	/**
	 * Unpublishing a product queues its `delete=true` row: a draft product
	 * leaves the feed query, so no full sync could remove it otherwise.
	 *
	 * @dataProvider provide_leaving_publish_statuses
	 * @param string $new_status Status the product moves to.
	 * @return void
	 */
	public function test_handle_status_transition_queues_delete_when_leaving_publish( string $new_status ) {
		$product = $this->create_simple_product_with_stock( 5 );

		$this->sut->handle_status_transition( $new_status, 'publish', get_post( $product->get_id() ) );

		$pending = get_option( WC_Stripe_Agentic_Commerce_Inventory_Tracker::PENDING_ARCHIVES_OPTION, [] );
		$this->assertArrayHasKey( $product->get_id(), $pending );
		$this->assertEquals( 'true', $pending[ $product->get_id() ]['delete'] );
	}

	/**
	 * Data provider of statuses a published product can move to that must queue
	 * a removal.
	 *
	 * @return array<string, array{0: string}>
	 */
	public function provide_leaving_publish_statuses(): array {
		return [
			'draft'   => [ 'draft' ],
			'private' => [ 'private' ],
			'pending' => [ 'pending' ],
		];
	}

	/**
	 * Statuses retained in the feed must use its eligibility decision, not a queued archive.
	 *
	 * @dataProvider provide_feed_status_transitions
	 * @param bool   $variation Whether to use a variation.
	 * @param array  $query_args Feed query overrides.
	 * @param string $hook Query filter used by the integration.
	 * @param bool   $restore Whether to trash and restore after the status change.
	 * @param bool   $sync Eligibility filter result.
	 * @param array  $statuses Product statuses to save in order.
	 * @param bool   $expect_archive Whether a removal should remain queued.
	 */
	public function test_status_transition_respects_feed_statuses( bool $variation, array $query_args, string $hook, bool $restore, bool $sync, array $statuses, bool $expect_archive ): void {
		if ( $variation ) {
			$parent  = WC_Helper_Product::create_variation_product();
			$product = wc_get_product( $parent->get_children()[0] );
		} else {
			$product = $this->create_simple_product_with_stock( 5 );
		}
		$this->complete_onboarding();
		$this->sut->register_hooks();
		$query_filter = static fn( $args ) => array_merge( $args, $query_args );
		$sync_filter  = static fn() => $sync;
		add_filter( $hook, $query_filter );
		add_filter( 'wc_stripe_agentic_commerce_should_sync_product', $sync_filter );
		try {
			foreach ( $statuses as $status ) {
				$product->set_status( $status );
				$product->save();
			}
			if ( $restore ) {
				wp_trash_post( $product->get_id() );
				$this->assertArrayHasKey( $product->get_id(), get_option( WC_Stripe_Agentic_Commerce_Inventory_Tracker::PENDING_ARCHIVES_OPTION, [] ) );
				wp_untrash_post( $product->get_id() );
			}

			$product = wc_get_product( $product->get_id() );
			$pending = get_option( WC_Stripe_Agentic_Commerce_Inventory_Tracker::PENDING_ARCHIVES_OPTION, [] );
			$this->assertSame( end( $statuses ), $product->get_status() );
			$this->assertSame( $expect_archive, isset( $pending[ $product->get_id() ] ) );
			$row = ( new WC_Stripe_Agentic_Commerce_Product_Mapper() )->map_product( $product );
			$this->assertSame( ! $sync, WC_Stripe_Agentic_Commerce_Product_Mapper::is_delete_row( $row ) );
		} finally {
			remove_filter( $hook, $query_filter );
			remove_filter( 'wc_stripe_agentic_commerce_should_sync_product', $sync_filter );
		}
	}

	public function provide_feed_status_transitions(): array {
		$hook = 'wc_stripe_agentic_commerce_product_query_args';
		return [
			'default simple'           => [ false, [], $hook, false, true, [ 'draft' ], true ],
			'default variation'        => [ true, [], $hook, false, true, [ 'draft' ], true ],
			'included simple'          => [ false, [ 'status' => [ 'publish', 'draft' ] ], $hook, false, true, [ 'draft' ], false ],
			'included variation'       => [ true, [ 'status' => [ 'publish', 'draft' ] ], $hook, false, true, [ 'draft' ], false ],
			'restored simple'          => [ false, [ 'status' => [ 'publish', 'draft' ] ], $hook, true, true, [ 'draft' ], false ],
			'restored variation'       => [ true, [ 'status' => [ 'publish', 'draft' ] ], $hook, true, true, [ 'draft' ], false ],
			'excluded in feed'         => [ false, [ 'status' => [ 'publish', 'draft' ] ], $hook, false, false, [ 'draft' ], false ],
			'upstream filter'          => [ true, [ 'status' => [ 'publish', 'draft' ] ], 'woocommerce_product_feed_args', false, true, [ 'draft' ], false ],
			'legacy status key'        => [ false, [ 'post_status' => 'draft' ], $hook, false, true, [ 'draft' ], false ],
			'comma separated'          => [ false, [ 'status' => 'publish,draft' ], $hook, false, true, [ 'draft' ], false ],
			'any status'               => [ false, [ 'status' => 'any' ], $hook, false, true, [ 'draft' ], false ],
			'any omits auto-draft'     => [ false, [ 'status' => 'any' ], $hook, false, true, [ 'auto-draft' ], true ],
			'leave selected simple'    => [ false, [ 'status' => [ 'publish', 'draft' ] ], $hook, false, true, [ 'draft', 'pending' ], true ],
			'leave selected variation' => [ true, [ 'status' => [ 'publish', 'draft' ] ], $hook, false, true, [ 'draft', 'pending' ], true ],
			'excluded then leave'      => [ false, [ 'status' => [ 'publish', 'draft' ] ], $hook, false, false, [ 'draft', 'pending' ], true ],
			'leave any status'         => [ false, [ 'status' => 'any' ], $hook, false, true, [ 'draft', 'auto-draft' ], true ],
		];
	}

	/**
	 * Returning to `publish` cancels a queued removal so a quick unpublish and
	 * republish doesn't delete a live product from Stripe's catalog.
	 *
	 * @return void
	 */
	public function test_handle_status_transition_cancels_pending_on_republish() {
		$product = $this->create_simple_product_with_stock( 5 );

		$this->sut->handle_status_transition( 'draft', 'publish', get_post( $product->get_id() ) );
		$this->assertArrayHasKey( $product->get_id(), get_option( WC_Stripe_Agentic_Commerce_Inventory_Tracker::PENDING_ARCHIVES_OPTION, [] ) );

		$this->sut->handle_status_transition( 'publish', 'draft', get_post( $product->get_id() ) );
		$this->assertArrayNotHasKey( $product->get_id(), get_option( WC_Stripe_Agentic_Commerce_Inventory_Tracker::PENDING_ARCHIVES_OPTION, [] ) );
	}

	/**
	 * The trash transition is left to the `wp_trash_post` hook (which fires
	 * while the product still loads), and transitions between two non-publish
	 * statuses or on non-product posts must not queue anything.
	 *
	 * @return void
	 */
	public function test_handle_status_transition_ignores_trash_non_publish_and_non_products() {
		$product = $this->create_simple_product_with_stock( 5 );
		$page_id = $this->factory()->post->create( [ 'post_type' => 'page' ] );

		$this->sut->handle_status_transition( 'trash', 'publish', get_post( $product->get_id() ) );
		$this->sut->handle_status_transition( 'draft', 'pending', get_post( $product->get_id() ) );
		$this->sut->handle_status_transition( 'draft', 'publish', get_post( $page_id ) );

		$this->assertEmpty( get_option( WC_Stripe_Agentic_Commerce_Inventory_Tracker::PENDING_ARCHIVES_OPTION, [] ) );
	}

	/**
	 * Capture variation IDs before a variable parent's deletion erases
	 * inherited identifiers; the parent itself is not a feed entry.
	 *
	 * @return void
	 */
	public function test_track_product_archive_expands_variable_parent_to_variations() {
		$parent        = WC_Helper_Product::create_variation_product();
		$variation_ids = $parent->get_children();

		$this->sut->track_product_archive( $parent );

		$pending = get_option( WC_Stripe_Agentic_Commerce_Inventory_Tracker::PENDING_ARCHIVES_OPTION, [] );

		$this->assertArrayNotHasKey( $parent->get_id(), $pending, 'The parent itself was never a feed entry.' );
		foreach ( $variation_ids as $variation_id ) {
			$this->assertArrayHasKey( $variation_id, $pending );
			$this->assertEquals( 'true', $pending[ $variation_id ]['delete'] );
		}
	}

	// -------------------------------------------------------------------------
	// handle_product_type_change
	// -------------------------------------------------------------------------

	/**
	 * Real saves invoke WooCommerce's variation cleanup before our type hook.
	 * Only IDs without an eligible owner should reach the archive upload.
	 *
	 * @dataProvider provide_product_type_changes
	 * @param string $old_type Original product type.
	 * @param string $new_type Converted product type.
	 * @param bool   $inherits_sku Whether a variation inherits the parent SKU.
	 * @param array  $expected_ids IDs that must be removed.
	 */
	public function test_product_type_changes_remove_only_obsolete_ids( string $old_type, string $new_type, bool $inherits_sku, array $expected_ids ): void {
		$class   = 'WC_Product_' . ucfirst( $old_type );
		$product = new $class();
		$product->set_name( 'Type change product' );
		$product->set_status( 'publish' );
		$product->set_sku( 'type-parent' );
		$product->set_regular_price( '20' );
		$product->save();

		$add_variations = static function () use ( $product, $inherits_sku ) {
			foreach ( [ $inherits_sku ? '' : 'type-child-a', 'type-child-b' ] as $sku ) {
				$variation = new WC_Product_Variation();
				$variation->set_parent_id( $product->get_id() );
				// New variations have not read inherited fields when stock hooks run.
				$variation->set_parent_data( $product->get_data() );
				$variation->set_status( 'publish' );
				$variation->set_sku( $sku );
				$variation->set_regular_price( '20' );
				$variation->save();
			}
		};
		if ( 'variable' === $old_type ) {
			$add_variations();
		}

		$this->complete_onboarding();
		$this->sut->register_hooks();
		WC_Stripe_API::set_secret_key( 'sk_test_fake' );
		$uploaded_ids = [];
		add_filter(
			'wc_stripe_agentic_commerce_files_api_pre_request',
			function ( $pre, $path ) use ( &$uploaded_ids ) {
				$uploaded_ids = $this->read_column_from_csv( $path, 'id' );
				return [ 'id' => 'file_type_change' ];
			},
			10,
			2
		);
		add_filter(
			'wc_stripe_agentic_commerce_import_set_pre_request',
			static fn() => [
				'id'     => 'impset_type_change',
				'status' => 'pending',
			]
		);

		$class     = 'WC_Product_' . ucfirst( $new_type );
		$converted = new $class( $product->get_id() );
		$converted->save();
		$this->assertSame( $new_type, wc_get_product( $product->get_id() )->get_type() );
		if ( 'variable' === $new_type ) {
			$add_variations();
		}

		$this->sut->sync_archives();
		$this->assertEqualsCanonicalizing( $expected_ids, $uploaded_ids );
		$this->assertEmpty( get_option( WC_Stripe_Agentic_Commerce_Inventory_Tracker::PENDING_ARCHIVES_OPTION ) );
	}

	public function provide_product_type_changes(): array {
		return [
			'simple to external'       => [ 'simple', 'external', false, [ 'type-parent' ] ],
			'simple to grouped'        => [ 'simple', 'grouped', false, [ 'type-parent' ] ],
			'variable with own SKUs'   => [ 'simple', 'variable', false, [ 'type-parent' ] ],
			'variable with shared SKU' => [ 'simple', 'variable', true, [] ],
			'simple retaining a SKU'   => [ 'variable', 'simple', true, [ 'type-child-b' ] ],
			'variable to external'     => [ 'variable', 'external', false, [ 'type-child-a', 'type-child-b' ] ],
			'previously excluded type' => [ 'grouped', 'simple', false, [] ],
		];
	}

	/**
	 * The queued removal targets the feed id the product was exported under:
	 * the SKU when one exists, not the numeric product ID.
	 *
	 * @return void
	 */
	public function test_track_product_archive_uses_sku_feed_id() {
		$product = $this->create_simple_product_with_stock( 5 );
		$product->set_sku( 'ARCHIVE-SKU-1' );
		$product->save();

		$this->sut->track_product_archive( $product );

		$pending = get_option( WC_Stripe_Agentic_Commerce_Inventory_Tracker::PENDING_ARCHIVES_OPTION, [] );
		$this->assertEquals( 'ARCHIVE-SKU-1', $pending[ $product->get_id() ]['id'] );
	}

	/**
	 * Real lifecycle hooks must retain the exported ID without sending catalog fields.
	 *
	 * @dataProvider provide_removal_lifecycles
	 * @param bool   $variable Whether to create a variable family.
	 * @param string $status Initial publication status.
	 * @param string $action Lifecycle sequence.
	 * @param bool   $custom_id Whether an integration customizes the exported ID.
	 */
	public function test_removal_lifecycle_payload( bool $variable, string $status, string $action, bool $custom_id ): void {
		$product = $variable ? new WC_Product_Variable() : new WC_Product_Simple();
		$product->set_name( 'Private catalog title' );
		$product->set_description( 'Private catalog description' );
		$product->set_regular_price( '12.34' );
		$product->set_sku( '0' );
		$product->set_status( $status );
		$product->save();
		if ( $variable ) {
			foreach ( [ 1, 2 ] as $index ) {
				$child = new WC_Product_Variation();
				$child->set_parent_id( $product->get_id() );
				$child->set_status( 'publish' );
				$child->set_regular_price( '12.34' );
				$child->save();
			}
		}
		$this->complete_onboarding();
		$this->sut->register_hooks();
		WC_Stripe_API::set_secret_key( 'sk_test_fake' );
		$map = static function ( $row ) {
			$row['id'] = 'mapped-' . $row['id'];
			return $row;
		};
		if ( $custom_id ) {
			add_filter( 'wc_stripe_agentic_commerce_map_product', $map );
		}
		$rows = [];
		add_filter(
			'wc_stripe_agentic_commerce_files_api_pre_request',
			static function ( $pre, $path ) use ( &$rows ) {
				$handle = fopen( $path, 'r' );
				$header = fgetcsv( $handle );
				while ( false !== ( $values = fgetcsv( $handle ) ) ) {
					$rows[] = array_combine( $header, $values );
				}
				fclose( $handle );
				return [ 'id' => 'file_lifecycle' ];
			},
			10,
			2
		);
		add_filter(
			'wc_stripe_agentic_commerce_import_set_pre_request',
			static fn() => [
				'id'     => 'impset_lifecycle',
				'status' => 'pending',
			]
		);
		try {
			if ( false !== strpos( $action, 'unpublish' ) ) {
				$product->set_status( 'draft' );
				$product->save();
			}
			if ( false !== strpos( $action, 'trash' ) ) {
				wp_trash_post( $product->get_id() );
			}
			if ( false !== strpos( $action, 'delete' ) ) {
				wp_delete_post( $product->get_id(), true );
			}
			$this->sut->sync_archives();
			$this->assertNotEmpty( $rows );
			foreach ( $rows as $row ) {
				$this->assertSame(
					[
						'id'     => $custom_id ? 'mapped-0' : '0',
						'delete' => 'true',
					],
					array_filter( $row, static fn( $value ) => '' !== $value )
				);
			}
			$this->assertEmpty( get_option( WC_Stripe_Agentic_Commerce_Inventory_Tracker::PENDING_ARCHIVES_OPTION ) );
		} finally {
			remove_filter( 'wc_stripe_agentic_commerce_map_product', $map );
		}
	}

	public function provide_removal_lifecycles(): array {
		return [
			'never published trash'        => [ false, 'draft', 'trash', false ],
			'never published delete'       => [ false, 'draft', 'delete', true ],
			'never published family'       => [ true, 'draft', 'delete', false ],
			'simple unpublish cascade'     => [ false, 'publish', 'unpublish_trash_delete', true ],
			'family unpublish cascade'     => [ true, 'publish', 'unpublish_trash_delete', true ],
			'family trash'                 => [ true, 'publish', 'trash', false ],
			'family force delete'          => [ true, 'publish', 'delete', false ],
			'family trash then delete'     => [ true, 'publish', 'trash_delete', false ],
			'custom ID on unpublish alone' => [ false, 'publish', 'unpublish', true ],
		];
	}

	/**
	 * Removing one shared-SKU variation must not delete its live sibling.
	 *
	 * @dataProvider provide_child_removals
	 * @param string $action Child lifecycle operation.
	 */
	public function test_shared_id_archive_is_cancelled( string $action ): void {
		$parent = WC_Helper_Product::create_variation_product();
		$parent->set_sku( 'shared-archive' );
		$parent->save();
		$children = $parent->get_children();
		foreach ( $children as $id ) {
			$child = wc_get_product( $id );
			$child->set_sku( '' );
			$child->save();
		}
		$this->complete_onboarding();
		$this->sut->register_hooks();
		WC_Stripe_API::set_secret_key( 'sk_test_fake' );
		if ( 'disable' === $action ) {
			$child = wc_get_product( $children[0] );
			$child->set_status( 'private' );
			$child->save();
		} else {
			wp_delete_post( $children[0], true );
		}
		$this->assertNotEmpty( get_option( WC_Stripe_Agentic_Commerce_Inventory_Tracker::PENDING_ARCHIVES_OPTION ) );
		$pending = get_option( WC_Stripe_Agentic_Commerce_Inventory_Tracker::PENDING_ARCHIVES_OPTION );
		$filter  = function ( $sync ) use ( $action ) {
			if ( 'exception' === $action ) {
				throw new Exception( 'Family eligibility unavailable' );
			}
			return $sync;
		};
		add_filter( 'wc_stripe_agentic_commerce_should_sync_product', $filter );
		$uploaded = [];
		add_filter(
			'wc_stripe_agentic_commerce_files_api_pre_request',
			function ( $pre, $path ) use ( &$uploaded ) {
				$uploaded = $this->read_column_from_csv( $path, 'id' );
				return [ 'id' => 'file_shared' ];
			},
			10,
			2
		);
		add_filter(
			'wc_stripe_agentic_commerce_import_set_pre_request',
			static fn() => [
				'id'     => 'impset_shared',
				'status' => 'pending',
			]
		);
		update_option( WC_Stripe_Agentic_Commerce_Integration::LAST_UPLOAD_OPTION, [ 'hash' => 'existing' ] );
		try {
			$this->sut->sync_archives();
			$this->assertSame( [], $uploaded );
			if ( 'exception' === $action ) {
				$this->assertSame( $pending, get_option( WC_Stripe_Agentic_Commerce_Inventory_Tracker::PENDING_ARCHIVES_OPTION ) );
				$this->assertSame( [ 'hash' => 'existing' ], get_option( WC_Stripe_Agentic_Commerce_Integration::LAST_UPLOAD_OPTION ) );
			} else {
				$this->assertEmpty( get_option( WC_Stripe_Agentic_Commerce_Inventory_Tracker::PENDING_ARCHIVES_OPTION ) );
			}
		} finally {
			remove_filter( 'wc_stripe_agentic_commerce_should_sync_product', $filter );
			delete_option( WC_Stripe_Agentic_Commerce_Integration::LAST_UPLOAD_OPTION );
		}
	}

	public function provide_child_removals(): array {
		return [ [ 'disable' ], [ 'delete' ], [ 'exception' ] ];
	}

	/**
	 * Eligibility callbacks can queue removals that still need a family check.
	 *
	 * @dataProvider provide_removals_during_family_check
	 * @param bool $shared_id Whether the late removal shares an eligible sibling's ID.
	 */
	public function test_archives_queued_during_family_check_are_deferred( bool $shared_id ): void {
		$parent = WC_Helper_Product::create_variation_product();
		$parent->set_sku( 'shared-archive' );
		$parent->save();
		$children = $parent->get_children();
		foreach ( $children as $id ) {
			$child = wc_get_product( $id );
			$child->set_sku( '' );
			$child->save();
		}
		$late_id = $shared_id ? $children[1] : $this->create_simple_product_with_stock( 1 )->get_id();
		$this->complete_onboarding();
		$this->sut->register_hooks();
		WC_Stripe_API::set_secret_key( 'sk_test_fake' );
		as_unschedule_all_actions( WC_Stripe_Agentic_Commerce_Inventory_Tracker::ARCHIVE_SCHEDULED_ACTION );
		wp_delete_post( $children[0], true );

		$queued = false;
		$retry  = false;
		$filter = function ( $sync ) use ( $late_id, $shared_id, &$queued, &$retry ) {
			if ( ! $queued ) {
				$queued = true;
				wp_delete_post( $late_id, true );
			}
			return $shared_id && ! $retry ? false : $sync;
		};
		add_filter( 'wc_stripe_agentic_commerce_should_sync_product', $filter );
		$uploaded = [];
		add_filter(
			'wc_stripe_agentic_commerce_files_api_pre_request',
			function ( $pre, $path ) use ( &$uploaded ) {
				$uploaded[] = $this->read_column_from_csv( $path, 'id' );
				return [ 'id' => 'file_deferred' ];
			},
			10,
			2
		);
		add_filter(
			'wc_stripe_agentic_commerce_import_set_pre_request',
			static fn() => [
				'id'     => 'impset_deferred',
				'status' => 'pending',
			]
		);
		$action_query = [
			'hook'   => WC_Stripe_Agentic_Commerce_Inventory_Tracker::ARCHIVE_SCHEDULED_ACTION,
			'group'  => 'wc-stripe',
			'status' => ActionScheduler_Store::STATUS_PENDING,
		];
		try {
			$actions = as_get_scheduled_actions( $action_query, 'ids' );
			$this->assertCount( 1, $actions );
			$action_id = (int) reset( $actions );
			ActionScheduler::runner()->process_action( $action_id, 'PHPUnit' );
			$this->assertSame( ActionScheduler_Store::STATUS_COMPLETE, ActionScheduler::store()->get_status( $action_id ) );
			$this->assertSame( [], $uploaded );
			$pending = get_option( WC_Stripe_Agentic_Commerce_Inventory_Tracker::PENDING_ARCHIVES_OPTION, [] );
			$this->assertCount( 2, $pending );
			$this->assertArrayHasKey( $children[0], $pending );
			$this->assertArrayHasKey( $late_id, $pending );

			$actions = as_get_scheduled_actions( $action_query, 'ids' );
			$this->assertCount( 1, $actions );
			$retry     = true;
			$action_id = (int) reset( $actions );
			ActionScheduler::runner()->process_action( $action_id, 'PHPUnit' );
			$this->assertSame( ActionScheduler_Store::STATUS_COMPLETE, ActionScheduler::store()->get_status( $action_id ) );
			$this->assertSame( $shared_id ? [] : [ [ (string) $late_id ] ], $uploaded );
			$this->assertEmpty( get_option( WC_Stripe_Agentic_Commerce_Inventory_Tracker::PENDING_ARCHIVES_OPTION ) );
		} finally {
			remove_filter( 'wc_stripe_agentic_commerce_should_sync_product', $filter );
			as_unschedule_all_actions( WC_Stripe_Agentic_Commerce_Inventory_Tracker::ARCHIVE_SCHEDULED_ACTION );
		}
	}

	public function provide_removals_during_family_check(): array {
		return [
			'unrelated removal with shared original' => [ false ],
			'shared removal without shared original' => [ true ],
		];
	}

	/**
	 * Variable status changes use full-feed removals, avoiding stale child archives.
	 *
	 * @dataProvider provide_parent_restore_paths
	 * @param bool $trash Use trash/restore instead of draft/republish.
	 * @param bool $override Explicitly include children of an unpublished parent.
	 */
	public function test_parent_republish_preserves_child_eligibility( bool $trash, bool $override ): void {
		$parent   = WC_Helper_Product::create_variation_product();
		$children = $parent->get_children();
		$disabled = wc_get_product( $children[0] );
		$disabled->set_status( 'private' );
		$disabled->save();
		$this->complete_onboarding();
		$this->sut->register_hooks();
		if ( $override ) {
			add_filter( 'wc_stripe_agentic_commerce_should_sync_product', '__return_true' );
		}
		try {
			if ( $trash ) {
				wp_trash_post( $parent->get_id() );
				wp_untrash_post( $parent->get_id() );
			} else {
				$parent->set_status( 'draft' );
				$parent->save();
				$this->assertEmpty( get_option( WC_Stripe_Agentic_Commerce_Inventory_Tracker::PENDING_ARCHIVES_OPTION ) );
				$row = ( new WC_Stripe_Agentic_Commerce_Product_Mapper() )->map_product( wc_get_product( $children[1] ) );
				$this->assertSame( ! $override, WC_Stripe_Agentic_Commerce_Product_Mapper::is_delete_row( $row ) );
			}
			$parent = wc_get_product( $parent->get_id() );
			$parent->set_status( 'publish' );
			$parent->save();
			$pending = get_option( WC_Stripe_Agentic_Commerce_Inventory_Tracker::PENDING_ARCHIVES_OPTION, [] );
			$this->assertArrayNotHasKey( $children[1], $pending );
			if ( $trash ) {
				$this->assertArrayHasKey( $children[0], $pending );
			}
		} finally {
			remove_filter( 'wc_stripe_agentic_commerce_should_sync_product', '__return_true' );
		}
	}

	public function provide_parent_restore_paths(): array {
		return [ [ false, false ], [ false, true ], [ true, false ] ];
	}
}
