<?php

use PHPUnit\Framework\MockObject\MockObject;

/**
 * Class Allowed_Payment_Request_Button_Types_Update_Test
 *
 * Allowed_Payment_Request_Button_Types_Update unit tests.
 */
class Allowed_Payment_Request_Button_Types_Update_Test extends WP_UnitTestCase {

	/**
	 * Stripe gateway mock.
	 *
	 * @var MockObject|WC_Stripe_UPE_Payment_Gateway
	 */
	private $gateway_mock;

	/**
	 * @var Allowed_Payment_Request_Button_Types_Update
	 */
	private $migration;

	public function set_up() {
		parent::set_up();

		$this->gateway_mock = $this->getMockBuilder( WC_Stripe_UPE_Payment_Gateway::class )
									->disableOriginalConstructor()
									->getMock();
		$this->migration    = $this->getMockBuilder( Allowed_Payment_Request_Button_Types_Update::class )
									->disableOriginalConstructor()
									->onlyMethods( [ 'get_gateway' ] )
									->getMock();
	}

	/**
	 * @dataProvider deprecated_values_provider
	 */
	public function test_it_maps_deprecated_button_type_values( string $button_type, string $branded_type, string $expected_mapped_value ) {
		$old_settings = [
			'payment_request_button_type'         => $button_type,
			'payment_request_button_branded_type' => $branded_type,
		];

		$this->setup_environment( $old_settings );
		$this->gateway_mock->expects( $this->once() )
							->method( 'update_option' )
							->with( 'payment_request_button_type', $expected_mapped_value );

		$this->migration->maybe_migrate();
	}

	/**
	 * @dataProvider not_deprecated_values_provider
	 */
	public function test_it_does_not_map_values_other_than_deprecated( $button_type ) {
		$this->setup_environment( [ 'payment_request_button_type' => $button_type ] );
		$this->gateway_mock->expects( $this->never() )
							->method( 'update_option' );

		$this->migration->maybe_migrate();
	}

	private function setup_environment( $settings ) {
		$this->gateway_mock->method( 'get_option' )
						->willReturnCallback(
							function ( $key ) use ( $settings ) {
								return isset( $settings[ $key ] ) ? $settings[ $key ] : '';
							}
						);
		$this->migration->method( 'get_gateway' )->willReturn( $this->gateway_mock );
	}

	public function deprecated_values_provider() {
		return [
			'branded with type = short mapped to default' => [ 'branded', 'short', 'default' ],
			'branded with type != short mapped to buy'    => [ 'branded', 'foo', 'buy' ],
			'branded with missing type mapped to buy'     => [ 'branded', '', 'buy' ],
			'custom mapped to buy'                        => [ 'custom', '', 'buy' ],
		];
	}

	public function not_deprecated_values_provider() {
		return [
			'empty value' => [ '' ],
			[ 'foo' ],
			[ 'default' ],
			[ 'buy' ],
			[ 'donate' ],
		];
	}

	/** @dataProvider provide_stored_button_types */
	public function test_preserves_other_stored_settings( string $button_type, string $expected_type ): void {
		$before = [
			'payment_request_button_type'         => $button_type,
			'payment_request_button_branded_type' => 'long',
			'saved_cards'                         => 'no',
			'express_checkout_button_locations'   => [],
			'merchant_extension_setting'          => 'keep',
		];
		// Adding the option bypasses onboarding defaults applied by update hooks.
		delete_option( 'woocommerce_stripe_settings' );
		add_option( 'woocommerce_stripe_settings', $before );
		$gateway = woocommerce_gateway_stripe()->get_main_stripe_gateway();
		$gateway->init_settings();
		$this->assertSame( $before, get_option( 'woocommerce_stripe_settings' ) );

		$expected                                = $before;
		$expected['payment_request_button_type'] = $expected_type;
		$migration                               = new Allowed_Payment_Request_Button_Types_Update();
		$migration->maybe_migrate();
		$this->assertSame( $expected, get_option( 'woocommerce_stripe_settings' ) );
		$migration->maybe_migrate();
		$this->assertSame( $expected, get_option( 'woocommerce_stripe_settings' ) );
	}

	public function provide_stored_button_types(): array {
		return [
			'deprecated type is migrated' => [ 'custom', 'buy' ],
			'merchant choice is kept'     => [ 'donate', 'donate' ],
		];
	}
}
