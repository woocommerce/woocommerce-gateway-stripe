<?php

use PHPUnit\Framework\MockObject\MockObject;

/**
 * Class Migrate_Payment_Request_Data_To_Express_Checkout_Data
 *
 * Allowed_Payment_Request_Button_Types_Update unit tests.
 */
class Migrate_Payment_Request_Data_To_Express_Checkout_Data_Test extends WP_UnitTestCase {

	/**
	 * Stripe gateway mock.
	 *
	 * @var MockObject|WC_Stripe_UPE_Payment_Gateway
	 */
	private $gateway_mock;

	/**
	 * @var Migrate_Payment_Request_Data_To_Express_Checkout_Data
	 */
	private $migration;

	public function set_up() {
		parent::set_up();

		$this->gateway_mock = $this->getMockBuilder( WC_Stripe_UPE_Payment_Gateway::class )
					->disableOriginalConstructor()
					->getMock();
		$this->migration    = $this->getMockBuilder( Migrate_Payment_Request_Data_To_Express_Checkout_Data::class )
					->disableOriginalConstructor()
					->onlyMethods( [ 'get_gateway' ] )
					->getMock();
	}

	public function test_migration_not_executed_when_data_already_migrated() {
		$this->setup_environment( [ 'express_checkout' => 'yes' ] );

		$this->gateway_mock->expects( $this->never() )
			->method( 'update_option' );

		$this->migration->maybe_migrate();
	}

	public function test_prb_settings_data_migration_to_ece_settings_data() {
		$this->setup_environment( [] );

		$this->gateway_mock->expects( $this->exactly( 5 ) )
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

	/** @dataProvider provide_stored_express_checkout */
	public function test_preserves_other_stored_settings( string $express_checkout ): void {
		$before = [
			'payment_request'                  => 'no',
			'payment_request_button_type'      => 'buy',
			'payment_request_button_theme'     => 'light',
			'payment_request_button_size'      => 'large',
			'payment_request_button_locations' => [],
			'express_checkout'                 => $express_checkout,
			'saved_cards'                      => 'no',
			'merchant_extension_setting'       => 'keep',
		];
		delete_option( 'woocommerce_stripe_settings' );
		add_option( 'woocommerce_stripe_settings', $before );
		$gateway = woocommerce_gateway_stripe()->get_main_stripe_gateway();
		$gateway->init_settings();
		$this->assertSame( $before, get_option( 'woocommerce_stripe_settings' ) );

		$expected = $before;
		if ( '' === $express_checkout ) {
			$expected['express_checkout']                  = 'no';
			$expected['express_checkout_button_type']      = 'buy';
			$expected['express_checkout_button_theme']     = 'light';
			$expected['express_checkout_button_size']      = 'large';
			$expected['express_checkout_button_locations'] = [];
		}
		$migration = new Migrate_Payment_Request_Data_To_Express_Checkout_Data();
		$migration->maybe_migrate();
		$this->assertSame( $expected, get_option( 'woocommerce_stripe_settings' ) );
		$migration->maybe_migrate();
		$this->assertSame( $expected, get_option( 'woocommerce_stripe_settings' ) );
	}

	public function provide_stored_express_checkout(): array {
		return [
			'empty target is migrated' => [ '' ],
			'opt-out is preserved'     => [ 'no' ],
			'opt-in is preserved'      => [ 'yes' ],
		];
	}
}
