<?php

require_once __DIR__ . '/class-wc-stripe-upgrade-http-fake.php';

/**
 * Upgrade tests need fresh request state while keeping persisted options and caches.
 */
trait WC_Stripe_Upgrade_Requests {
	private array $bookkeeping_options = [
		'wc_stripe_version',
		'wc_stripe_whats_new_note_version',
		'wc_stripe_show_style_notice',
		'wc_stripe_show_sca_notice',
		'wc_stripe_show_stripe_first_method_notice',
		'wc_stripe_show_ocs_ap_banner',
		'wc_stripe_show_ap_only_banner',
		'wc_stripe_show_ocs_only_banner',
		'wc_stripe_ocs_ap_default_on_migration_ran',
		'wc_stripe_express_checkout_cpm_location_migrated',
		'wc_stripe_restored_adaptive_pricing_after_amount_mismatch',
		'wc_stripe_failed_refund_email_additional_content_cleared',
		'wc_stripe_removed_duplicate_webhook_keys',
		'woocommerce_stripe_subscriptions_legacy_sepa_tokens_updated',
		'wc_stripe_radar_blocked_renewals_scan_started',
		'wc_stripe_radar_blocked_renewals_scan_complete',
		'wc_stripe_radar_blocked_renewals_scan_cursor',
		'wc_stripe_radar_blocked_renewals_notice_dismissed',
		// Webhook monitoring is diagnostic state, not a merchant preference.
		'wc_stripe_wh_monitor_began_at',
		'wc_stripe_wh_last_success_at',
		'wc_stripe_wh_last_failure_at',
		'wc_stripe_wh_last_error',
		'wc_stripe_wh_live_pending_webhooks',
		'wc_stripe_wh_test_monitor_began_at',
		'wc_stripe_wh_test_last_success_at',
		'wc_stripe_wh_test_last_failure_at',
		'wc_stripe_wh_test_last_error',
		'wc_stripe_wh_test_pending_webhooks',
	];

	private $http;
	private $original_account;
	private array $saved_properties = [];
	private array $request_hooks    = [];

	public function set_up() {
		parent::set_up();
		// Leftover account mocks must not bypass the HTTP fixture's account data.
		$this->original_account            = WC_Stripe::get_instance()->account;
		WC_Stripe::get_instance()->account = new WC_Stripe_Account( WC_Stripe::get_instance()->connect, WC_Stripe_API::class );
		foreach ( [
			[ WC_Stripe::get_instance(), 'stripe_gateway' ],
			[ WC_Stripe_API::class, 'instance' ],
			[ WC_Stripe_API::class, 'secret_key' ],
			[ WC_Stripe_Payment_Method_Configurations::class, 'primary_configuration' ],
			[ WC_Stripe_Database_Cache::class, 'in_memory_cache' ],
			[ WC_Stripe_Hook_Manager::class, 'instance' ],
		] as [ $target, $name ] ) {
			$property = new ReflectionProperty( $target, $name );
			$property->setAccessible( true );
			$object                   = is_object( $target ) ? $target : null;
			$this->saved_properties[] = [ $property, $object, $property->getValue( $object ) ];
			$property->setValue( $object, 'in_memory_cache' === $name ? [] : null );
		}
		update_option( 'active_plugins', [ plugin_basename( WC_STRIPE_MAIN_FILE ) ] );
		update_option( 'woocommerce_allow_tracking', 'no' );
		update_option( 'woocommerce_currency', 'USD' );
	}

	public function tear_down() {
		if ( $this->http ) {
			remove_filter( 'pre_http_request', [ $this->http, 'intercept' ], 1 );
		}
		parent::tear_down();
		foreach ( $this->saved_properties as [ $property, $object, $value ] ) {
			$property->setValue( $object, $value );
		}
		WC_Stripe::get_instance()->account = $this->original_account;
	}

	private function sort_keys( array $values ): array {
		// Map key order is immaterial; selection order, types and absent keys are not.
		foreach ( $values as &$value ) {
			if ( is_array( $value ) ) {
				$value = $this->sort_keys( $value );
			}
		}
		if ( array_keys( $values ) !== array_keys( array_values( $values ) ) ) {
			ksort( $values );
		}
		return $values;
	}

	private function read_settings(): array {
		$controller = new WC_REST_Stripe_Settings_Controller( WC_Stripe::get_instance()->get_main_stripe_gateway() );
		$response   = $controller->get_settings();
		$this->assertSame( 200, $response->get_status() );
		return $response->get_data();
	}

	private function snapshot(): array {
		global $wpdb;
		// Caches use wcstripe_cache_ and are intentionally outside the merchant option
		// namespace. New unclassified wc_stripe_/woocommerce_stripe_ rows must fail.
		$names  = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_name = %s", $wpdb->esc_like( 'wc_stripe_' ) . '%', $wpdb->esc_like( 'woocommerce_stripe_' ) . '%', $wpdb->esc_like( 'woocommerce_wc_stripe_' ) . '%', 'woocommerce_gateway_order' )
		);
		$result = [];
		foreach ( array_diff( $names, $this->bookkeeping_options ) as $name ) {
			$result[ $name ] = get_option( $name );
		}
		return $result;
	}

	private function seed_options( array $options ): void {
		foreach ( array_keys( $this->snapshot() ) as $name ) {
			delete_option( $name );
		}
		foreach ( $this->bookkeeping_options as $name ) {
			delete_option( $name );
		}
		foreach ( [ 'live', 'test' ] as $mode ) {
			foreach ( [
				WC_Stripe_Account::ACCOUNT_CACHE_KEY,
				'payment_method_configuration',
				'webhook_status',
				WC_Stripe_Payment_Method_Configurations::FETCH_FAILURE_COOLDOWN_CACHE_KEY,
			] as $key ) {
				WC_Stripe_Database_Cache::delete_with_mode( $key, $mode );
			}
		}
		delete_option( WC_Stripe_Payment_Method_Configurations::FETCH_COOLDOWN_OPTION_KEY );
		foreach ( $options as $name => $value ) {
			// update_option() would apply today's onboarding defaults and consume
			// migration markers before the historical stored state is exercised.
			delete_option( $name );
			add_option( $name, $value, '', false );
			$this->assertSame( $value, get_option( $name ), "Fixture did not round-trip: $name" );
		}
	}

	private function clone_hooks(): array {
		global $wp_filter;
		return array_map(
			static function ( $hook ) {
				return clone $hook;
			},
			$wp_filter
		);
	}

	private function new_request(): void {
		global $wp_filter;
		// Recreate request-scoped objects without deleting persistent cache rows or
		// migration flags. Restore hooks so abandoned gateways cannot handle writes.
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$wp_filter = array_map(
			static function ( $hook ) {
				return clone $hook;
			},
			$this->request_hooks
		);
		foreach ( $this->saved_properties as [ $property, $object ] ) {
			$property->setValue( $object, 'in_memory_cache' === $property->getName() ? [] : null );
		}
	}
}
