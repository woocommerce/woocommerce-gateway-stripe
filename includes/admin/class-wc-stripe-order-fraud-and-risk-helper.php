<?php

abstract class WC_Stripe_Order_Fraud_And_Risk_Helper {
	public const STRIPE_CHARGE_FRAUD_FLAGS_META_NAME = 'stripe_charge_fraud_and_risk_flags';

	private const STRIPE_CHARGE_FRAUD_FLAGS_PROPERTIES = [
		'outcome.risk_level',
		'outcome.risk_score',
		'outcome.type',
		'outcome.reason',
		'fraud_details',
		'payment_method_details.card.checks',
		'payment_method_details.card.three_d_secure',
	];

	/**
	 * Copies a nested object property to a destination array using the provided path.
	 *
	 * @since x.x.x
	 * @param object $src_object      The source object.
	 * @param array  $dst_array       The destination array.
	 * @param array  $path_components The path.
	 * @return void
	 */
	private static function create_array_value_from_object( $src_object, &$dst_array, $path_components ): void {
		$path_valid          = [];
		$path_valid_value    = null;
		$num_path_components = count( $path_components );

		$ref = $src_object;

		for ( $i = 0; $i < $num_path_components; $i++ ) {
			if ( ! is_object( $ref ) ) {
				break;
			}

			$path_component = $path_components[ $i ];
			if ( ! property_exists( $ref, $path_component ) ) {
				$path_valid       = [];
				$path_valid_value = null;
				break;
			}

			$path_valid[] = $path_component;

			if ( $num_path_components - 1 === $i ) {
				$path_valid_value = $ref->{$path_component};
				break;
			}

			$ref = $ref->{$path_component};
		}

		if ( count( $path_valid ) === $num_path_components ) {
			$ref                       = &$dst_array;
			$num_path_valid_components = count( $path_valid );
			for ( $i = 0; $i < $num_path_valid_components; $i++ ) {
				$path_valid_component = $path_valid[ $i ];

				if ( $num_path_valid_components - 1 === $i ) {
					$ref[ $path_valid_component ] = $path_valid_value;
					break;
				}

				$ref = &$ref[ $path_valid_component ];
			}
		}
	}

	/**
	 * Sets an order fraud and risk meta from a charge object.
	 *
	 * @since x.x.x
	 * @param WC_Order $order  The order.
	 * @param object $charge The charge.
	 * @return void
	 */
	public static function set_order_transaction_fraud_flags( $order, $charge ): void {
		$fraud_flags_meta = [
			'charge_id' => $charge->id ?? '',
		];

		foreach ( self::STRIPE_CHARGE_FRAUD_FLAGS_PROPERTIES as $fraud_flags_property ) {
			$path_components = explode( '.', $fraud_flags_property );
			self::create_array_value_from_object( $charge, $fraud_flags_meta, $path_components );
		}

		$order->update_meta_data( self::STRIPE_CHARGE_FRAUD_FLAGS_META_NAME, (string) wp_json_encode( $fraud_flags_meta ) );
		$order->save();
	}

	/**
	 * A charge can gain fraud data after its webhook snapshot, so reload it before reading the order's flags.
	 *
	 * @since x.x.x
	 * @param WC_Order $order The order.
	 * @return bool Whether the flags were refreshed.
	 */
	public static function refresh_order_fraud_and_risk_flags( WC_Order $order ): bool {
		$charge_id = $order->get_transaction_id();
		if ( ! is_string( $charge_id ) || '' === $charge_id ) {
			return false;
		}

		$charge = WC_Stripe_API::retrieve( 'charges/' . rawurlencode( $charge_id ) );
		if ( ! is_object( $charge ) || is_wp_error( $charge ) || ( $charge->id ?? null ) !== $charge_id ) {
			return false;
		}

		self::set_order_transaction_fraud_flags( $order, $charge );
		return true;
	}

	/**
	 * Return an order fraud and risk flags.
	 *
	 * @since x.x.x
	 * @param WC_Order $order  The order.
	 * @return StdClass|null
	 */
	public static function get_order_transaction_fraud_and_risk_flags( $order ) {
		if ( $order->meta_exists( self::STRIPE_CHARGE_FRAUD_FLAGS_META_NAME ) ) {
			$fraud_flags_as_json = $order->get_meta( self::STRIPE_CHARGE_FRAUD_FLAGS_META_NAME, true );
			$fraud_flags         = json_decode( $fraud_flags_as_json );
			$transaction_id      = $order->get_transaction_id();

			// Failed-charge webhooks can store flags without populating WooCommerce's transaction ID.
			if ( is_string( $transaction_id ) && '' !== $transaction_id && isset( $fraud_flags->charge_id ) && $fraud_flags->charge_id !== $transaction_id ) {
				return null;
			}

			return $fraud_flags;
		}

		return null;
	}

	/**
	 * Return an order fraud and risk flags if any.
	 *
	 * @since x.x.x
	 * @param WC_Order $order The order.
	 * @return StdClass|null
	 */
	public static function order_has_transaction_fraud_flags_risk( $order ) {
		$fraud_flags = self::get_order_transaction_fraud_and_risk_flags( $order );

		$check = $fraud_flags->outcome->risk_level ?? null;

		if ( ! is_null( $check ) && ( 'elevated' === $check || 'highest' === $check ) ) {
			return $fraud_flags;
		}

		$check = $fraud_flags->fraud_details ?? null;

		if ( is_object( $check ) && ( 'fraudulent' === ( $check->stripe_report ?? '' ) || 'fraudulent' === ( $check->user_report ?? '' ) ) ) {
			return $fraud_flags;
		}

		$check = $fraud_flags->payment_method_details->card->checks->cvc_check ?? null;

		if ( ! is_null( $check ) && 'fail' === $check ) {
			return $fraud_flags;
		}

		$check = $fraud_flags->payment_method_details->card->checks->address_line1_check ?? null;

		if ( ! is_null( $check ) && 'fail' === $check ) {
			return $fraud_flags;
		}

		$check = $fraud_flags->payment_method_details->card->checks->address_postal_code_check ?? null;

		if ( ! is_null( $check ) && 'fail' === $check ) {
			return $fraud_flags;
		}

		$check = $fraud_flags->payment_method_details->card->three_d_secure->result ?? null;

		if ( ! is_null( $check ) && 'failed' === $check ) {
			return $fraud_flags;
		}

		return null;
	}
}
