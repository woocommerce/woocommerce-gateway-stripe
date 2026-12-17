<?php

class Sepa_Tokens_For_Other_Methods_Settings_Update_Test extends WP_UnitTestCase {
	/** @dataProvider provide_stored_sepa_settings */
	public function test_preserves_other_stored_settings( string $legacy, string $ideal, string $bancontact, string $expected_ideal, string $expected_bancontact ): void {
		$before = [
			'sepa_tokens_for_other_methods' => $legacy,
			'sepa_tokens_for_ideal'         => $ideal,
			'sepa_tokens_for_bancontact'    => $bancontact,
			'saved_cards'                   => 'no',
			'capture'                       => 'no',
			'merchant_extension_setting'    => 'keep',
		];
		delete_option( 'woocommerce_stripe_settings' );
		add_option( 'woocommerce_stripe_settings', $before );
		$gateway = woocommerce_gateway_stripe()->get_main_stripe_gateway();
		$gateway->init_settings();
		$this->assertSame( $before, get_option( 'woocommerce_stripe_settings' ) );

		$expected                               = $before;
		$expected['sepa_tokens_for_ideal']      = $expected_ideal;
		$expected['sepa_tokens_for_bancontact'] = $expected_bancontact;
		$migration                              = new Sepa_Tokens_For_Other_Methods_Settings_Update();
		$migration->maybe_migrate();
		$this->assertSame( $expected, get_option( 'woocommerce_stripe_settings' ) );
		$migration->maybe_migrate();
		$this->assertSame( $expected, get_option( 'woocommerce_stripe_settings' ) );
	}

	public function provide_stored_sepa_settings(): array {
		return [
			'empty targets inherit the legacy opt-in'  => [ 'yes', '', '', 'yes', 'yes' ],
			'empty targets inherit the legacy opt-out' => [ 'no', '', '', 'no', 'no' ],
			'merchant opt-outs are preserved'          => [ 'yes', 'no', 'no', 'no', 'no' ],
			'independent choices are preserved'        => [ 'yes', 'yes', 'no', 'yes', 'no' ],
		];
	}
}
