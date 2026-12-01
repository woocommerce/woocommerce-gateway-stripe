<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * WC_Stripe_Checkout_State class.
 *
 * @since x.x.x
 */
final class WC_Stripe_Checkout_State {

	private const CHECKOUT_TYPE_CLASSIC   = 'classic';
	private const CHECKOUT_TYPE_STORE_API = 'store_api';

	/**
	 * The checkout types indexed by order ID.
	 *
	 * @var array<string, string>
	 */
	private array $checkout_types = [];

	/**
	 * Set the checkout type for an order.
	 *
	 * @param string $checkout_type The checkout type.
	 * @param int    $order_id      The order ID.
	 * @return void
	 */
	private function set_checkout_type( string $checkout_type, int $order_id ): void {
		$this->checkout_types[ (string) $order_id ] = $checkout_type; // @phpstan-ignore assign.propertyType (PHPStan does not allow the int cast to string for the array key.)
	}

	/**
	 * Get the checkout type for an order.
	 *
	 * @param int $order_id The order ID.
	 * @return string
	 */
	private function get_checkout_type( int $order_id ): string {
		return $this->checkout_types[ (string) $order_id ] ?? self::CHECKOUT_TYPE_CLASSIC;
	}

	/**
	 * Set the checkout type to store API.
	 *
	 * @param int $order_id The order ID.
	 * @return void
	 */
	public function set_store_api_checkout( int $order_id ): void {
		$this->set_checkout_type( self::CHECKOUT_TYPE_STORE_API, $order_id );
	}

	/**
	 * Set the checkout type to classic.
	 *
	 * @param int $order_id The order ID.
	 * @return void
	 */
	public function set_classic_checkout( int $order_id ): void {
		$this->set_checkout_type( self::CHECKOUT_TYPE_CLASSIC, $order_id );
	}

	/**
	 * Are we processing a store API checkout?
	 *
	 * @param int $order_id The order ID.
	 * @return bool
	 */
	public function is_store_api_checkout( int $order_id ): bool {
		return self::CHECKOUT_TYPE_STORE_API === $this->get_checkout_type( $order_id );
	}

	/**
	 * Are we processing a classic checkout?
	 *
	 * @param int $order_id The order ID.
	 * @return bool
	 */
	public function is_classic_checkout( int $order_id ): bool {
		return self::CHECKOUT_TYPE_CLASSIC === $this->get_checkout_type( $order_id );
	}
}
