<?php
/**
 * Stripe Agentic Commerce Inventory Tracker
 *
 * Tracks WooCommerce stock changes and batches them into incremental inventory
 * feed updates sent to Stripe via the inventory_feed ImportSet format.
 *
 * @package WooCommerce_Stripe
 * @since 10.6.0
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Automattic\WooCommerce\Enums\ProductStatus;
use Automattic\WooCommerce\Enums\ProductType;

/**
 * Tracks product stock changes and syncs incremental inventory updates to Stripe.
 *
 * Stock changes are batched in a WordPress option and uploaded as an inventory_feed
 * one minute after the first change, reducing API load compared to full catalog syncs.
 *
 * @since 10.6.0
 */
class WC_Stripe_Agentic_Commerce_Inventory_Tracker {

	/**
	 * Option key used to store pending inventory updates.
	 *
	 * @var string
	 */
	public const PENDING_UPDATES_OPTION = 'wc_stripe_agentic_pending_inventory';

	/**
	 * Option key used to store pending product archives.
	 *
	 * @var string
	 */
	public const PENDING_ARCHIVES_OPTION = 'wc_stripe_agentic_pending_archives';

	/**
	 * Action Scheduler hook name for inventory sync.
	 *
	 * @var string
	 */
	public const SCHEDULED_ACTION = 'wc_stripe_agentic_commerce_sync_inventory';

	/**
	 * Action Scheduler hook name for archive sync.
	 *
	 * @var string
	 */
	public const ARCHIVE_SCHEDULED_ACTION = 'wc_stripe_agentic_commerce_sync_archives';

	/**
	 * Maximum number of pending updates before falling back to full catalog sync.
	 *
	 * @var int
	 */
	public const MAX_PENDING_UPDATES = 1000;

	/**
	 * Delay in seconds before processing a batch of stock changes.
	 *
	 * @var int
	 */
	public const BATCH_DELAY_SECONDS = 60;

	/**
	 * Register WordPress hooks.
	 *
	 * @since 10.6.0
	 * @return void
	 */
	public function register_hooks(): void {
		if ( 'yes' !== get_option( WC_Stripe_Agentic_Commerce_Integration::ENABLED_OPTION, 'no' ) ) {
			return;
		}

		add_action( 'woocommerce_product_set_stock', [ $this, 'track_stock_change' ] );
		add_action( 'woocommerce_variation_set_stock', [ $this, 'track_stock_change' ] );
		add_action( self::SCHEDULED_ACTION, [ $this, 'sync_inventory' ] );
		// Use WordPress-level hooks rather than WooCommerce data-store hooks
		// (woocommerce_before_delete_product / woocommerce_trash_product) because
		// the data-store hooks only fire through the REST API or programmatic
		// $product->delete() calls, not through the WordPress admin UI.
		add_action( 'before_delete_post', [ $this, 'maybe_track_product_archive' ] );
		add_action( 'wp_trash_post', [ $this, 'maybe_track_product_archive' ] );
		// Products leaving the feed query need a queued removal; entering
		// `publish` cancels one. Children of unpublished variable parents remain
		// in the full feed, which handles their removals. Untrash
		// restores to draft by default, so an unconditional `untrash_post`
		// cancel would leave a draft product live on Stripe.
		add_action( 'transition_post_status', [ $this, 'handle_status_transition' ], 10, 3 );
		// A type change out of the feed query (e.g. simple→grouped) fires no
		// status transition, so it needs its own removal hook.
		add_action( 'woocommerce_product_type_changed', [ $this, 'handle_product_type_change' ], 10, 3 );
		add_action( self::ARCHIVE_SCHEDULED_ACTION, [ $this, 'sync_archives' ] );
	}

	/**
	 * Track a stock quantity change for a product.
	 *
	 * Stores the change in the pending updates option and schedules a sync
	 * 60 seconds later if one is not already scheduled. Multiple changes
	 * within that window are batched into a single upload.
	 *
	 * @since 10.6.0
	 * @param \WC_Product $product The product whose stock changed.
	 * @return void
	 */
	public function track_stock_change( \WC_Product $product ): void {
		if ( ! WC_Stripe_Agentic_Commerce_Product_Mapper::should_sync_product( $product ) ) {
			// Evict any stale entries that were queued before the visibility filter
			// flipped — otherwise a now-excluded product would still flush to Stripe
			// on the next batch.
			$this->evict_pending_entries( $product->get_id() );
			return;
		}

		$pending = get_option( self::PENDING_UPDATES_OPTION, [] );

		// Once we hit the threshold, stop accumulating — sync_inventory() will
		// clear the queue and allow the regular full catalog sync to catch up.
		if ( count( $pending ) >= self::MAX_PENDING_UPDATES ) {
			return;
		}

		// Use the WooCommerce product ID as sku_id. get_sku() is not used because SKUs
		// are optional in WooCommerce and may be empty or non-unique, whereas product IDs
		// are guaranteed to be unique and always present.
		$pending[ $product->get_id() ] = [
			'sku_id'    => $product->get_id(),
			'quantity'  => $product->get_stock_quantity(),
			'timestamp' => time(),
		];

		update_option( self::PENDING_UPDATES_OPTION, $pending, false );

		if ( function_exists( 'as_has_scheduled_action' ) && ! as_has_scheduled_action( self::SCHEDULED_ACTION ) ) {
			as_schedule_single_action( time() + self::BATCH_DELAY_SECONDS, self::SCHEDULED_ACTION, [], 'wc-stripe' );
		}
	}

	/**
	 * Route a WordPress post deletion or trash event to track_product_archive() if it is a product.
	 *
	 * Hooked to before_delete_post and wp_trash_post so that product removals via the
	 * WordPress admin UI are captured in addition to programmatic / REST API deletions.
	 * Loads the WC_Product so the feed id (SKU or product ID) can be captured before
	 * the product is permanently deleted.
	 *
	 * @since 10.6.0
	 * @param int $post_id The ID of the post being deleted or trashed.
	 * @return void
	 */
	public function maybe_track_product_archive( int $post_id ): void {
		if ( ! in_array( get_post_type( $post_id ), [ 'product', 'product_variation' ], true ) ) {
			return;
		}

		$product = wc_get_product( $post_id );
		if ( ! $product ) {
			return;
		}

		$this->track_product_archive( $product );
	}

	/**
	 * Queue or cancel a removal when a product's post status changes.
	 *
	 * Trash is skipped here: `wp_trash_post` fires before the status is written,
	 * while the product still loads cleanly, and handles that path.
	 *
	 * @since 11.1.0
	 * @param string  $new_status Status the post is entering.
	 * @param string  $old_status Status the post is leaving.
	 * @param WP_Post $post       The post being transitioned.
	 * @return void
	 */
	public function handle_status_transition( $new_status, $old_status, $post ): void {
		if ( ! $post instanceof WP_Post || ! in_array( $post->post_type, [ 'product', 'product_variation' ], true ) ) {
			return;
		}

		if ( $new_status === $old_status || ProductStatus::TRASH === $new_status ) {
			return;
		}

		if ( ProductStatus::PUBLISH === $new_status ) {
			// The next full sync re-adds the product anyway; an unflushed
			// removal would only cause pointless delete/re-add churn.
			$this->maybe_cancel_pending_archive( (int) $post->ID );
			return;
		}

		if ( ProductStatus::PUBLISH !== $old_status ) {
			return;
		}

		$product = wc_get_product( $post->ID );
		if ( ! $product || $product->is_type( ProductType::VARIABLE ) ) {
			return;
		}

		$this->track_product_archive( $product );
	}

	/**
	 * Remove a product from the pending archives queue when it returns to `publish`.
	 *
	 * If a merchant trashes or unpublishes a product and then republishes it
	 * before the 60-second batch window elapses, this prevents the queued
	 * `delete=true` row from removing a live product from Stripe's catalog.
	 *
	 * @since 10.6.0
	 * @param int $post_id The ID of the post being restored.
	 * @return void
	 */
	public function maybe_cancel_pending_archive( int $post_id ): void {
		if ( ! in_array( get_post_type( $post_id ), [ 'product', 'product_variation' ], true ) ) {
			return;
		}

		$pending = get_option( self::PENDING_ARCHIVES_OPTION, [] );
		if ( isset( $pending[ $post_id ] ) ) {
			unset( $pending[ $post_id ] );
			if ( empty( $pending ) ) {
				delete_option( self::PENDING_ARCHIVES_OPTION );
			} else {
				update_option( self::PENDING_ARCHIVES_OPTION, $pending, false );
			}
		}
	}

	/**
	 * Remove any pending inventory entry queued for $product_id.
	 *
	 * Called when the visibility filter votes false so a product queued before
	 * the filter flipped doesn't still flush a stock delta on the next batch.
	 * Pending archives are deliberately left alone: they are `delete=true`
	 * removal signals, valid for excluded products.
	 *
	 * @since 10.8.0
	 * @param int $product_id Product ID to evict.
	 * @return void
	 */
	private function evict_pending_entries( int $product_id ): void {
		$updates = get_option( self::PENDING_UPDATES_OPTION, [] );
		if ( isset( $updates[ $product_id ] ) ) {
			unset( $updates[ $product_id ] );
			if ( empty( $updates ) ) {
				delete_option( self::PENDING_UPDATES_OPTION );
			} else {
				update_option( self::PENDING_UPDATES_OPTION, $updates, false );
			}
		}
	}

	/**
	 * Re-check `should_sync_product()` for each pending inventory entry and drop
	 * the ones whose filter outcome flipped to false between enqueue and flush.
	 *
	 * The event-driven eviction in `track_stock_change()` only fires when a
	 * follow-up event arrives, so a product hidden mid-window would otherwise
	 * still ship its queued row. Permanently-deleted products are dropped too:
	 * the delta references a SKU that no longer exists. Pending archives are
	 * never pruned — `delete=true` rows stay valid regardless of eligibility.
	 *
	 * @since 10.8.0
	 * @param string $option_key Pending option to prune.
	 * @return array Pruned pending entries — also persisted back to `$option_key` if anything changed.
	 */
	private function prune_stale_pending_entries( string $option_key ): array {
		$pending = get_option( $option_key, [] );
		if ( empty( $pending ) ) {
			return [];
		}

		$kept = [];
		foreach ( $pending as $id => $row ) {
			$product = wc_get_product( $id );
			if ( $product && WC_Stripe_Agentic_Commerce_Product_Mapper::should_sync_product( $product ) ) {
				$kept[ $id ] = $row;
			}
		}

		if ( count( $kept ) === count( $pending ) ) {
			return $pending;
		}

		if ( empty( $kept ) ) {
			delete_option( $option_key );
		} else {
			update_option( $option_key, $kept, false );
		}
		return $kept;
	}

	/**
	 * Track a product removal (permanent delete, trash, or unpublish) for deletion on Stripe.
	 *
	 * Captures the feed id before the product disappears and queues a
	 * `delete=true` row. Runs even for excluded products — a delete is
	 * idempotent, and bailing on eligibility would mean exclude-then-trash
	 * inside one resync window never lands a removal. Also evicts the product's
	 * pending inventory delta and schedules the flush.
	 *
	 * @since 10.6.0
	 * @param \WC_Product $product The product being deleted, trashed, or unpublished.
	 * @return void
	 */
	public function track_product_archive( \WC_Product $product ): void {
		// Variations are the actual feed entries and a parent's status change
		// doesn't cascade to them — expand the parent into its children.
		$products = [ $product ];
		if ( $product->is_type( ProductType::VARIABLE ) ) {
			$products = $this->load_variations( $product->get_id() );
		}

		$this->queue_removals( $products );
	}

	/**
	 * Queue a removal when a product's type change takes it out of the feed query.
	 *
	 * Only leaving-the-feed transitions matter: entering ones are picked up by
	 * the next full sync, and a product that was never in the feed has nothing
	 * to remove.
	 *
	 * @since 11.1.0
	 * @param \WC_Product|mixed $product  The saved product, carrying the new type.
	 * @param string            $old_type Product type before the change.
	 * @param string            $new_type Product type after the change.
	 * @return void
	 */
	public function handle_product_type_change( $product, $old_type, $new_type ): void {
		if ( ! $product instanceof \WC_Product ) {
			return;
		}

		if ( ProductType::SIMPLE === $old_type ) {
			// For simple→variable on a SKU'd product, SKU-less variations inherit
			// the parent SKU as their feed id, so a delete could remove the live
			// variation row — and on that id collision the variation's upsert
			// overwrites the stale simple row anyway.
			$sku_collision = ProductType::VARIABLE === $new_type && '' !== $product->get_sku();
			if ( ! $sku_collision ) {
				$this->queue_removals( [ $product ] );
			}
			return;
		}

		if ( ProductType::VARIABLE === $old_type ) {
			$variations = $this->load_variations( $product->get_id() );

			// Mirror of the simple→variable guard above: SKU-less variations
			// inherit the parent SKU as their feed id, so on variable→simple
			// their delete rows would remove the simple row re-added under the
			// same id — and that upsert overwrites the stale variation rows on
			// the id collision anyway.
			if ( ProductType::SIMPLE === $new_type && '' !== $product->get_sku() ) {
				$sku        = $product->get_sku();
				$variations = array_values(
					array_filter(
						$variations,
						fn( $variation ) => WC_Stripe_Agentic_Commerce_Product_Mapper::get_feed_id( $variation ) !== $sku
					)
				);
			}

			// The variation posts survive the type switch; the orphaned-variation
			// eligibility check also converges them on the next full sync.
			$this->queue_removals( $variations );
		}
	}

	/**
	 * Load the variation products attached to a parent, regardless of the
	 * parent's current type — `WC_Product::get_children()` is only populated
	 * for variable products, and removal paths run after the parent stopped
	 * being one.
	 *
	 * @since 11.1.0
	 * @param int $parent_id Parent product ID.
	 * @return \WC_Product[]
	 */
	private function load_variations( int $parent_id ): array {
		$variation_ids = get_posts(
			[
				'post_type'   => 'product_variation',
				'post_parent' => $parent_id,
				'post_status' => 'any',
				'numberposts' => -1,
				'fields'      => 'ids',
			]
		);

		$variations = [];
		foreach ( $variation_ids as $variation_id ) {
			$variation = wc_get_product( $variation_id );
			if ( $variation instanceof \WC_Product ) {
				$variations[] = $variation;
			}
		}
		return $variations;
	}

	/**
	 * Queue `delete=true` rows for the given products and schedule the flush.
	 *
	 * @since 11.1.0
	 * @param \WC_Product[] $products Products to remove from Stripe's catalog.
	 * @return void
	 */
	private function queue_removals( array $products ): void {
		$pending = get_option( self::PENDING_ARCHIVES_OPTION, [] );
		$queued  = false;
		$mapper  = new WC_Stripe_Agentic_Commerce_Product_Mapper();

		foreach ( $products as $item ) {
			$this->evict_pending_entries( $item->get_id() );

			// Cascading deletion can erase an inherited SKU before the child hook
			// runs again. Keep the ID captured while the parent still existed.
			$pending[ $item->get_id() ] = [
				'id'        => $pending[ $item->get_id() ]['id'] ?? $mapper->get_removal_id( $item ),
				'parent_id' => $item->get_parent_id(),
				'delete'    => 'true',
				'timestamp' => time(),
			];
			$queued                     = true;
		}

		if ( ! $queued ) {
			return;
		}

		update_option( self::PENDING_ARCHIVES_OPTION, $pending, false );

		// A removal dropped here would be lost for good: these products already
		// left the feed query, so no later full sync can emit their delete rows.
		// A full queue (e.g. a bulk trash) is therefore queued anyway and drained
		// immediately instead of waiting out the batch delay.
		$is_full = count( $pending ) >= self::MAX_PENDING_UPDATES;
		if ( $is_full ) {
			WC_Stripe_Logger::warning(
				'Agentic Commerce: Pending archive threshold reached - flushing immediately',
				[ 'pending_count' => count( $pending ) ]
			);
		}

		if ( function_exists( 'as_has_scheduled_action' ) && ! as_has_scheduled_action( self::ARCHIVE_SCHEDULED_ACTION ) ) {
			$delay = $is_full ? 0 : self::BATCH_DELAY_SECONDS;
			as_schedule_single_action( time() + $delay, self::ARCHIVE_SCHEDULED_ACTION, [], 'wc-stripe' );
		}
	}

	/**
	 * Schedule an archive sync for rows that were queued while onboarding was incomplete.
	 *
	 * The archive action is scheduled only by delete events and is consumed when the
	 * onboarding gate turns it away, so those rows would otherwise wait for the next
	 * deletion. The full catalog sync cannot cover them: a deleted product is not in the feed.
	 *
	 * @return void
	 */
	public static function schedule_pending_archive_flush(): void {
		if ( empty( get_option( self::PENDING_ARCHIVES_OPTION, [] ) ) ) {
			return;
		}

		if ( function_exists( 'as_has_scheduled_action' ) && ! as_has_scheduled_action( self::ARCHIVE_SCHEDULED_ACTION ) ) {
			as_schedule_single_action( time() + self::BATCH_DELAY_SECONDS, self::ARCHIVE_SCHEDULED_ACTION, [], 'wc-stripe' );
		}
	}

	/**
	 * Generate an inventory feed CSV from pending stock updates.
	 *
	 * Returns a finalized CSV feed containing only SKU ID and quantity columns,
	 * or null if there are no pending updates.
	 *
	 * @since 10.6.0
	 * @return WC_Stripe_Agentic_Commerce_Csv_Feed|null Finalized feed, or null if nothing to sync.
	 */
	public function generate_inventory_feed(): ?WC_Stripe_Agentic_Commerce_Csv_Feed {
		$pending = get_option( self::PENDING_UPDATES_OPTION, [] );

		if ( empty( $pending ) ) {
			return null;
		}

		$feed = new WC_Stripe_Agentic_Commerce_Csv_Feed( 'stripe-inventory-feed' );
		$feed->set_columns( [ 'sku_id', 'inventory_quantity' ] );
		$feed->start();

		foreach ( $pending as $update ) {
			$feed->add_entry(
				[
					'sku_id'             => $update['sku_id'],
					'inventory_quantity' => $update['quantity'],
				]
			);
		}

		$feed->end();

		return $feed;
	}

	/**
	 * Execute inventory sync process.
	 *
	 * Called by Action Scheduler one minute after the first tracked stock change.
	 * Generates a minimal inventory CSV and uploads it to Stripe as an inventory_feed.
	 *
	 * On success, pending updates are cleared. On failure they are retained so
	 * the next scheduled sync can retry.
	 *
	 * If the number of pending updates exceeds MAX_PENDING_UPDATES, the queue is
	 * cleared and the regular full catalog sync will handle the backlog on its
	 * next run.
	 *
	 * @since 10.6.0
	 * @return void
	 */
	public function sync_inventory(): void {
		if ( ! WC_Stripe_Feature_Flags::is_agentic_commerce_enabled() ) {
			WC_Stripe_Logger::info( 'Agentic Commerce: Inventory sync skipped - feature not enabled' );
			return;
		}

		// Same gate as the full catalog sync: no delta may push before the
		// catalog itself is allowed to. Pending entries are retained so the
		// full sync covers them once onboarding completes.
		if ( ! WC_Stripe_Agentic_Commerce_Integration::is_onboarding_complete() ) {
			WC_Stripe_Logger::info( 'Agentic Commerce: Inventory sync skipped - onboarding incomplete' );
			return;
		}

		$pending = get_option( self::PENDING_UPDATES_OPTION, [] );

		if ( empty( $pending ) ) {
			WC_Stripe_Logger::info( 'Agentic Commerce: Inventory sync skipped - no pending updates' );
			return;
		}

		// Too many pending updates — fall back to full catalog sync on its next scheduled run.
		// Run this before the visibility re-check so an enormous queue still defers cleanly
		// instead of paying the per-row product load cost.
		if ( count( $pending ) >= self::MAX_PENDING_UPDATES ) {
			WC_Stripe_Logger::info(
				'Agentic Commerce: Inventory sync - pending update threshold exceeded, deferring to full catalog sync',
				[ 'pending_count' => count( $pending ) ]
			);
			delete_option( self::PENDING_UPDATES_OPTION );
			return;
		}

		// Re-check the visibility filter for each pending entry before flushing:
		// the outcome can flip between enqueue and the batch window elapsing,
		// and the event-driven eviction only catches products that get a
		// follow-up stock or archive event in that window.
		$pending = $this->prune_stale_pending_entries( self::PENDING_UPDATES_OPTION );

		if ( empty( $pending ) ) {
			WC_Stripe_Logger::info( 'Agentic Commerce: Inventory sync skipped - all pending updates pruned by visibility filter' );
			return;
		}

		$delivery = new WC_Stripe_Agentic_Commerce_Files_Api_Delivery( WC_Stripe_API::get_secret_key() );

		if ( ! $delivery->check_setup() ) {
			WC_Stripe_Logger::error( 'Agentic Commerce: Inventory sync skipped - Stripe API key not configured' );
			return;
		}

		$feed = null;
		try {
			$feed = $this->generate_inventory_feed();

			if ( null === $feed ) {
				return;
			}

			$result = $delivery->deliver_inventory_feed( $feed );

			WC_Stripe_Logger::info(
				'Agentic Commerce: Inventory feed uploaded',
				[
					'updates'       => count( $pending ),
					'import_set_id' => $result['import_set_id'] ?? null,
					'status'        => $result['status'] ?? 'unknown',
				]
			);

			// Remove only the entries that were included in this sync, preserving any
			// new stock changes that arrived while the upload was in progress.
			$current_pending = get_option( self::PENDING_UPDATES_OPTION, [] );
			$remaining       = array_diff_key( $current_pending, $pending );
			if ( empty( $remaining ) ) {
				delete_option( self::PENDING_UPDATES_OPTION );
			} else {
				update_option( self::PENDING_UPDATES_OPTION, $remaining, false );
			}

			// Clean up the temporary file.
			$file_path = $feed->get_file_path();
			if ( ! empty( $file_path ) && file_exists( $file_path ) ) {
				wp_delete_file( $file_path );
			}
		} catch ( Exception $e ) {
			WC_Stripe_Logger::error(
				'Agentic Commerce: Inventory sync failed',
				[
					'error' => $e->getMessage(),
					'code'  => $e->getCode(),
				]
			);

			// Clean up the temporary file even on failure.
			// $feed is non-null here: if generate_inventory_feed() returned null we
			// would have returned early before any exception could be thrown.
			$file_path = $feed->get_file_path();
			if ( ! empty( $file_path ) && file_exists( $file_path ) ) {
				wp_delete_file( $file_path );
			}

			// Reschedule a retry in case no new stock changes arrive to trigger a fresh sync.
			if ( function_exists( 'as_has_scheduled_action' ) && ! as_has_scheduled_action( self::SCHEDULED_ACTION ) ) {
				as_schedule_single_action( time() + self::BATCH_DELAY_SECONDS, self::SCHEDULED_ACTION, [], 'wc-stripe' );
			}
		}
	}

	/**
	 * Generate an archive feed CSV of `delete=true` rows from pending archives.
	 *
	 * Keeps the full column set to match the standard product_catalog_feed
	 * header layout; Stripe reads only `id` and `delete` from a removal row.
	 *
	 * @since 10.6.0
	 * @return WC_Stripe_Agentic_Commerce_Csv_Feed|null Finalized feed, or null if nothing to sync.
	 */
	public function generate_archive_feed(): ?WC_Stripe_Agentic_Commerce_Csv_Feed {
		$pending = get_option( self::PENDING_ARCHIVES_OPTION, [] );

		if ( empty( $pending ) ) {
			return null;
		}

		$columns = WC_Stripe_Agentic_Commerce_Feed_Schema::get_csv_headers();
		$feed    = new WC_Stripe_Agentic_Commerce_Csv_Feed( 'stripe-archive-feed' );
		$feed->set_columns( $columns );
		$feed->start();

		foreach ( $pending as $archive ) {
			// Older versions queued full rows, including never-published data.
			$entry           = array_fill_keys( $columns, null );
			$entry['id']     = $archive['id'] ?? null;
			$entry['delete'] = 'true';
			$feed->add_entry( $entry );
		}

		$feed->end();

		return $feed;
	}

	/**
	 * Execute archive sync process.
	 *
	 * Runs one minute after the first tracked deletion, trash, or unpublish and
	 * uploads the pending `delete=true` rows as a product_catalog_feed
	 * ImportSet. On failure the queue is retained for retry. Unlike inventory,
	 * it is neither deferred to the full sync (which cannot delete out-of-query
	 * products) nor pruned by eligibility (removals stay valid when excluded).
	 *
	 * @since 10.6.0
	 * @return void
	 */
	public function sync_archives(): void {
		if ( ! WC_Stripe_Feature_Flags::is_agentic_commerce_enabled() ) {
			WC_Stripe_Logger::info( 'Agentic Commerce: Archive sync skipped - feature not enabled' );
			return;
		}

		// Same gate as the full catalog sync: no delta may push before the
		// catalog itself is allowed to. Pending rows are retained; the settings
		// handler schedules a flush once onboarding completes, since a deleted
		// product is not in the full feed. Post-onboarding disables are handled
		// by the final checkout-disabled feed, not by archive deltas.
		if ( ! WC_Stripe_Agentic_Commerce_Integration::is_onboarding_complete() ) {
			WC_Stripe_Logger::info( 'Agentic Commerce: Archive sync skipped - onboarding incomplete' );
			return;
		}

		$pending = get_option( self::PENDING_ARCHIVES_OPTION, [] );

		if ( empty( $pending ) ) {
			WC_Stripe_Logger::info( 'Agentic Commerce: Archive sync skipped - no pending archives' );
			return;
		}

		$delivery = new WC_Stripe_Agentic_Commerce_Files_Api_Delivery( WC_Stripe_API::get_secret_key() );

		if ( ! $delivery->check_setup() ) {
			WC_Stripe_Logger::error( 'Agentic Commerce: Archive sync skipped - Stripe API key not configured' );
			return;
		}

		$feed = null;
		try {
			// Wait until flush: siblings still look live during a parent deletion.
			$mapper = new WC_Stripe_Agentic_Commerce_Product_Mapper();
			$shared = array_filter(
				$pending,
				fn( $row ) => $mapper->has_eligible_family_member( (int) ( $row['parent_id'] ?? 0 ), (string) ( $row['id'] ?? '' ) )
			);
			if ( ! empty( $shared ) ) {
				$pending = array_diff_key( get_option( self::PENDING_ARCHIVES_OPTION, [] ), $shared );
				if ( empty( $pending ) ) {
					delete_option( self::PENDING_ARCHIVES_OPTION );
					return;
				}
				update_option( self::PENDING_ARCHIVES_OPTION, $pending, false );
			}

			$feed = $this->generate_archive_feed();

			if ( null === $feed ) {
				return;
			}

			$result = $delivery->deliver( $feed );
			// A republished catalog may match the old hash despite this removal.
			delete_option( WC_Stripe_Agentic_Commerce_Integration::LAST_UPLOAD_OPTION );

			WC_Stripe_Logger::info(
				'Agentic Commerce: Archive feed uploaded',
				[
					'archives'      => count( $pending ),
					'import_set_id' => $result['import_set_id'] ?? null,
					'status'        => $result['status'] ?? 'unknown',
				]
			);

			// Remove only the entries that were included in this sync, preserving any
			// new archive events that arrived while the upload was in progress.
			$current_pending = get_option( self::PENDING_ARCHIVES_OPTION, [] );
			$remaining       = array_diff_key( $current_pending, $pending );
			if ( empty( $remaining ) ) {
				delete_option( self::PENDING_ARCHIVES_OPTION );
			} else {
				update_option( self::PENDING_ARCHIVES_OPTION, $remaining, false );
			}

			// Clean up the temporary file.
			$file_path = $feed->get_file_path();
			if ( ! empty( $file_path ) && file_exists( $file_path ) ) {
				wp_delete_file( $file_path );
			}
		} catch ( Exception $e ) {
			WC_Stripe_Logger::error(
				'Agentic Commerce: Archive sync failed',
				[
					'error' => $e->getMessage(),
					'code'  => $e->getCode(),
				]
			);

			// Family checks and feed creation can throw before a feed exists.
			$file_path = null !== $feed ? $feed->get_file_path() : null;
			if ( ! empty( $file_path ) && file_exists( $file_path ) ) {
				wp_delete_file( $file_path );
			}

			// Reschedule a retry in case no new archive events arrive to trigger a fresh sync.
			if ( function_exists( 'as_has_scheduled_action' ) && ! as_has_scheduled_action( self::ARCHIVE_SCHEDULED_ACTION ) ) {
				as_schedule_single_action( time() + self::BATCH_DELAY_SECONDS, self::ARCHIVE_SCHEDULED_ACTION, [], 'wc-stripe' );
			}
		}
	}
}
