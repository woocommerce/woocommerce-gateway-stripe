<?php

require_once __DIR__ . '/../../helpers/trait-wc-stripe-upgrade-requests.php';

/**
 * Migrations can overwrite each other's settings when several are eligible in one
 * upgrade, so this case also checks their combined effects through install().
 */
class WC_Stripe_Combined_Migrations_Upgrade_Test extends WP_UnitTestCase {
	use WC_Stripe_Upgrade_Requests;

	public function test_upgrade_from_10_7_applies_migrations_without_other_changes(): void {
		$options         = [
			'woocommerce_gateway_order'                             => [
				'bacs'          => '0',
				'stripe'        => '1',
				'stripe_klarna' => '2',
				'stripe_link'   => '3',
				'cod'           => '4',
			],
			'woocommerce_stripe_klarna_settings'                    => [
				'enabled' => 'no',
				'title'   => 'Merchant Klarna title',
			],
			'woocommerce_wc_stripe_failed_refund_admin_settings'    => [
				'enabled'            => 'no',
				'additional_content' => 'Contact the store owner before retrying this refund.',
			],
			'woocommerce_wc_stripe_failed_refund_customer_settings' => [
				'enabled'            => 'yes',
				'additional_content' => 'Our support team will contact you about your refund.',
			],
			'woocommerce_stripe_settings'                           => [
				'enabled'                                   => 'yes',
				'testmode'                                  => 'no',
				'publishable_key'                           => 'pk_live_upgrade_fixture',
				'secret_key'                                => 'sk_live_upgrade_fixture',
				'connection_type'                           => 'connect',
				'test_publishable_key'                      => 'pk_test_upgrade_fixture',
				'test_secret_key'                           => 'sk_test_upgrade_fixture',
				'test_connection_type'                      => 'connect',
				'webhook_secret'                            => 'whsec_live_old_fixture',
				'test_webhook_secret'                       => 'whsec_test_old_fixture',
				'webhook_data'                              => [
					'id'     => 'we_live_old',
					'url'    => WC_Stripe_Helper::get_webhook_url(),
					'secret' => 'sk_live_upgrade_fixture',
				],
				'test_webhook_data'                         => [
					'id'     => 'we_test_old',
					'url'    => WC_Stripe_Helper::get_webhook_url(),
					'secret' => 'sk_test_upgrade_fixture',
				],
				'upe_checkout_experience_enabled'           => 'yes',
				'upe_checkout_experience_accepted_payments' => [ 'card' ],
				'stripe_upe_payment_method_order'           => [ 'card', 'klarna', 'link' ],
				'pmc_enabled'                               => 'yes',
				'optimized_checkout_element'                => 'no',
				'adaptive_pricing'                          => 'no',
				'capture'                                   => 'yes',
				'saved_cards'                               => 'no',
				'sepa_tokens_for_ideal'                     => 'no',
				'sepa_tokens_for_bancontact'                => 'no',
				'express_checkout'                          => 'yes',
				'express_checkout_button_locations'         => [ 'cart' ],
				'amazon_pay_button_locations'               => [],
				'express_checkout_button_type'              => 'buy',
				'express_checkout_button_theme'             => 'light',
				'express_checkout_button_size'              => 'large',
				'logging'                                   => 'no',
				'merchant_extension_setting'                => [
					'enabled'   => false,
					'priority'  => 0,
					'locations' => [],
				],
			],
			'wc_stripe_version'                                     => '10.7.0',
		];
		$visible         = [
			'is_stripe_enabled'                 => true,
			'is_test_mode_enabled'              => false,
			'enabled_payment_method_ids'        => [ 'card' ],
			'ordered_payment_method_ids'        => [ 'card', 'klarna' ],
			'is_oc_enabled'                     => true,
			'is_ap_enabled'                     => true,
			'is_manual_capture_enabled'         => false,
			'is_saved_cards_enabled'            => false,
			'is_express_checkout_enabled'       => true,
			'express_checkout_button_locations' => [ 'cart' ],
			'link_button_locations'             => [ 'cart' ],
			'amazon_pay_button_locations'       => [],
			'express_checkout_button_type'      => 'buy',
			'express_checkout_button_theme'     => 'light',
			'express_checkout_button_size'      => 'large',
		];
		$events          = [
			'account.updated',
			'source.chargeable',
			'source.canceled',
			'charge.succeeded',
			'charge.failed',
			'charge.captured',
			'charge.dispute.created',
			'charge.dispute.closed',
			'charge.refunded',
			'charge.refund.updated',
			'review.opened',
			'review.closed',
			'payment_intent.processing',
			'payment_intent.succeeded',
			'payment_intent.payment_failed',
			'payment_intent.amount_capturable_updated',
			'payment_intent.requires_action',
			'setup_intent.succeeded',
			'setup_intent.setup_failed',
			'checkout.session.completed',
			'checkout.session.expired',
			'checkout.session.async_payment_succeeded',
			'checkout.session.async_payment_failed',
		];
		$pmc_preferences = [
			'card'       => 'on',
			'klarna'     => 'off',
			'link'       => 'off',
			'apple_pay'  => 'on',
			'google_pay' => 'on',
		];
		$this->http      = new WC_Stripe_Upgrade_HTTP_Fake( $events, '2025-09-30.clover', $pmc_preferences );
		add_filter( 'pre_http_request', [ $this->http, 'intercept' ], 1, 3 );
		$this->seed_options( $options );
		$expected            = $this->snapshot();
		$this->request_hooks = $this->clone_hooks();
		$this->assertNotSame( WC_STRIPE_VERSION, $options['wc_stripe_version'] );
		// Only the historical OC/AP rollout and Link migration may change merchant preferences.
		$expected['woocommerce_stripe_settings']['optimized_checkout_element'] = 'yes';
		$expected['woocommerce_stripe_settings']['adaptive_pricing']           = 'yes';
		$expected['woocommerce_stripe_settings']['link_button_locations']      = [ 'cart' ];
		// charge.expired requires endpoint replacement in both Stripe modes.
		$updated_events = $events;
		array_splice( $updated_events, 5, 0, [ 'charge.expired' ] );
		$writes = [];
		foreach ( [ 'live', 'test' ] as $mode ) {
			$prefix = 'live' === $mode ? '' : 'test_';
			$expected['woocommerce_stripe_settings'][ $prefix . 'webhook_data' ]   = [
				'id'             => 'we_' . $mode . '_new',
				'url'            => WC_Stripe_Helper::get_webhook_url(),
				'signing_secret' => 'whsec_' . $mode . '_new_fixture',
			];
			$expected['woocommerce_stripe_settings'][ $prefix . 'webhook_secret' ] = 'whsec_' . $mode . '_new_fixture';
			$writes[] = [
				'method' => 'POST',
				'path'   => '/v1/webhook_endpoints',
				'mode'   => $mode,
				'body'   => [
					'enabled_events' => $updated_events,
					'url'            => WC_Stripe_Helper::get_webhook_url(),
					'api_version'    => '2026-03-25.dahlia',
					'metadata'       => [ 'created_by' => 'woocommerce_gateway_stripe' ],
				],
			];
			$writes[] = [
				'method' => 'DELETE',
				'path'   => '/v1/webhook_endpoints/we_' . $mode . '_old',
				'mode'   => $mode,
				'body'   => [],
			];
		}

		foreach ( [ 'upgrade', 'rerun' ] as $attempt ) {
			$this->new_request();
			// Retain migration flags but rewind the version to exercise the one-shot guards.
			update_option( 'wc_stripe_version', $options['wc_stripe_version'] );
			WC_Stripe::get_instance()->get_main_stripe_gateway();
			WC_Stripe::get_instance()->install();
			$this->assertSame( WC_STRIPE_VERSION, get_option( 'wc_stripe_version' ) );
			$this->assertSame( $this->sort_keys( $expected ), $this->sort_keys( $this->snapshot() ), "$attempt: settings after install" );

			$this->new_request();
			$response = $this->read_settings();
			$this->assertSame( $this->sort_keys( $expected ), $this->sort_keys( $this->snapshot() ), "$attempt: settings after GET" );
			$this->assertSame( $this->sort_keys( $visible ), $this->sort_keys( array_intersect_key( $response, $visible ) ), "$attempt: merchant-visible settings" );
			$this->assertSame( [], $this->http->unexpected, "$attempt: unexpected HTTP" );
			$this->assertSame( $this->sort_keys( 'upgrade' === $attempt ? $writes : [] ), $this->sort_keys( $this->http->writes() ), "$attempt: Stripe writes" );
			$this->http->requests = [];
		}
	}
}
