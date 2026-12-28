<?php

/**
 * WC_Stripe_Migrate_Link_Button_Locations unit tests.
 */
class WC_Stripe_Migrate_Link_Button_Locations_Test extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();

		// Seed the settings option so update_main_stripe_settings() does not hit the
		// "option does not exist yet" branch of the pre_update_option_woocommerce_stripe_settings
		// filter, which would otherwise merge in gateway defaults (including link_button_locations)
		// and break these assertions.
		add_option( WC_Stripe_Helper::SETTINGS_OPTION, [] );
	}

	public function test_copies_payment_request_locations_when_link_setting_is_unset() {
		WC_Stripe_Helper::update_main_stripe_settings(
			[ 'express_checkout_button_locations' => [ 'checkout' ] ]
		);

		$migration = new WC_Stripe_Migrate_Link_Button_Locations();
		$migration->maybe_migrate();

		$settings = WC_Stripe_Helper::get_stripe_settings();
		$this->assertSame( [ 'checkout' ], $settings['link_button_locations'] );
	}

	public function test_copies_empty_payment_request_locations_when_link_setting_is_unset() {
		// Empty string is how the settings UI represents "all locations cleared".
		WC_Stripe_Helper::update_main_stripe_settings(
			[ 'express_checkout_button_locations' => '' ]
		);

		$migration = new WC_Stripe_Migrate_Link_Button_Locations();
		$migration->maybe_migrate();

		$settings = WC_Stripe_Helper::get_stripe_settings();
		$this->assertSame( '', $settings['link_button_locations'] );
	}

	public function test_does_not_overwrite_existing_link_locations() {
		WC_Stripe_Helper::update_main_stripe_settings(
			[
				'express_checkout_button_locations' => [ 'checkout' ],
				'link_button_locations'             => [ 'cart' ],
			]
		);

		$migration = new WC_Stripe_Migrate_Link_Button_Locations();
		$migration->maybe_migrate();

		$settings = WC_Stripe_Helper::get_stripe_settings();
		$this->assertSame( [ 'cart' ], $settings['link_button_locations'] );
	}

	public function test_skips_when_payment_request_locations_are_unset() {
		WC_Stripe_Helper::update_main_stripe_settings( [] );

		$migration = new WC_Stripe_Migrate_Link_Button_Locations();
		$migration->maybe_migrate();

		$settings = WC_Stripe_Helper::get_stripe_settings();
		$this->assertArrayNotHasKey( 'link_button_locations', $settings );
	}

	/** @dataProvider provide_preserved_locations */
	public function test_preserves_other_settings_and_later_merchant_edits( $locations ): void {
		$before = [
			'express_checkout_button_locations' => $locations,
			'optimized_checkout_element'        => 'no',
			'adaptive_pricing'                  => 'no',
			'saved_cards'                       => 'no',
			'merchant_extension_setting'        => 'keep',
		];
		delete_option( 'woocommerce_stripe_settings' );
		add_option( 'woocommerce_stripe_settings', $before );
		woocommerce_gateway_stripe()->get_main_stripe_gateway()->init_settings();
		$this->assertSame( $before, get_option( 'woocommerce_stripe_settings' ) );

		$expected                          = $before;
		$expected['link_button_locations'] = $locations;
		$migration                         = new WC_Stripe_Migrate_Link_Button_Locations();
		$migration->maybe_migrate();
		$this->assertSame( $expected, get_option( 'woocommerce_stripe_settings' ) );
		$migration->maybe_migrate();
		$this->assertSame( $expected, get_option( 'woocommerce_stripe_settings' ) );

		$expected['link_button_locations'] = [ 'product' ];
		update_option( 'woocommerce_stripe_settings', $expected );
		$migration->maybe_migrate();
		$this->assertSame( $expected, get_option( 'woocommerce_stripe_settings' ) );
	}

	public function provide_preserved_locations(): array {
		return [
			'cart only'          => [ [ 'cart' ] ],
			'empty selection'    => [ [] ],
			'legacy empty value' => [ '' ],
		];
	}
}
