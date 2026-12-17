<?php

/**
 * Tests for WC_Stripe_Fraud_Risk_Result.
 */
class WC_Stripe_Fraud_Risk_Result_Test extends WP_UnitTestCase {
	public function test_create_from_charge_preserves_fraud_and_risk_data(): void {
		$charge = (object) [
			'id'                     => 'ch_fraud_risk_result',
			'outcome'                => (object) [
				'risk_level'           => 'highest',
				'risk_score'           => 90,
				'type'                 => 'blocked',
				'reason'               => 'highest_risk_level',
				'rule'                 => 'block_if_high_risk',
				'seller_message'       => 'Stripe blocked this payment as too risky.',
				'network_status'       => 'not_sent_to_network',
				'advice_code'          => null,
				'network_advice_code'  => null,
				'network_decline_code' => null,
			],
			'fraud_details'          => (object) [ 'stripe_report' => 'fraudulent' ],
			'review'                 => 'prv_fraud_risk_result',
			'payment_method_details' => (object) [
				'type' => 'card',
				'card' => (object) [
					'last4'          => '4242',
					'checks'         => (object) [ 'cvc_check' => 'fail' ],
					'three_d_secure' => (object) [ 'result' => 'failed' ],
				],
			],
		];

		$result = WC_Stripe_Fraud_Risk_Result::create_from_charge( $charge, '2020-08-27' );

		$this->assertInstanceOf( WC_Stripe_Fraud_Risk_Result::class, $result );
		$this->assertSame( $charge->id, $result->get_charge_id() );
		$this->assertSame( '2020-08-27', $result->get_event_api_version() );
		$this->assertEquals( $charge->outcome, $result->get_outcome() );
		$this->assertEquals( $charge->fraud_details, $result->get_fraud_details() );
		$this->assertSame( $charge->review, $result->get_review() );
		$this->assertEquals( $charge->payment_method_details->card->checks, $result->get_payment_method_details()->card->checks );
		$this->assertEquals( $charge->payment_method_details->card->three_d_secure, $result->get_payment_method_details()->card->three_d_secure );
		$this->assertObjectNotHasProperty( 'last4', $result->get_payment_method_details()->card );
	}

	public function test_create_from_charge_excludes_unlisted_fields(): void {
		$charge = (object) [
			'id'                     => 'ch_filtered_fraud_risk_result',
			'outcome'                => (object) [
				'risk_level' => 'normal',
				'unlisted'   => 'value',
			],
			'payment_method_details' => (object) [
				'type' => 'card',
				'card' => (object) [
					'last4' => '4242',
				],
			],
			'amount'                 => 1000,
		];

		$result = WC_Stripe_Fraud_Risk_Result::create_from_charge( $charge );

		$this->assertSame( 'normal', $result->get_outcome()->risk_level );
		$this->assertNull( $result->get_outcome()->risk_score );
		$this->assertObjectNotHasProperty( 'unlisted', $result->get_outcome() );
		$this->assertObjectNotHasProperty( 'type', $result->get_payment_method_details() );
		$this->assertObjectNotHasProperty( 'last4', $result->get_payment_method_details()->card );
		$this->assertObjectNotHasProperty( 'amount', $result );
	}

	/**
	 * @dataProvider provide_charges_without_risk_data
	 * @param object $charge A charge without optional fraud and risk data.
	 */
	public function test_create_from_charge_handles_absent_risk_data( object $charge ): void {
		$result = WC_Stripe_Fraud_Risk_Result::create_from_charge( $charge );

		$this->assertSame( $charge->id, $result->get_charge_id() );
		$this->assertNull( $result->get_event_api_version() );
		$this->assertNull( $result->get_outcome() );
		$this->assertNull( $result->get_fraud_details() );
		$this->assertNull( $result->get_review() );
		$this->assertNull( $result->get_payment_method_details() );
	}

	public function provide_charges_without_risk_data(): array {
		return [
			'missing optional fields' => [ (object) [ 'id' => 'ch_missing_risk_data' ] ],
			'null optional fields'    => [
				(object) [
					'id'                     => 'ch_null_risk_data',
					'outcome'                => null,
					'fraud_details'          => null,
					'review'                 => null,
					'payment_method_details' => null,
				],
			],
			'non-card charge'         => [
				(object) [
					'id'                     => 'ch_sepa_risk_data',
					'payment_method_details' => (object) [ 'type' => 'sepa_debit' ],
				],
			],
		];
	}

	public function test_result_properties_are_protected(): void {
		$reflection = new ReflectionClass( WC_Stripe_Fraud_Risk_Result::class );
		foreach ( $reflection->getProperties() as $property ) {
			$this->assertTrue( $property->isProtected(), $property->getName() );
		}
	}

	/**
	 * @dataProvider provide_risk_accessor_values
	 * @param string      $accessor Accessor name without the get_ or has_ prefix.
	 * @param object      $charge Charge containing the value.
	 * @param mixed       $expected Expected value exposed by the getter.
	 * @param string|null $event_api_version Version supplied separately from the charge.
	 */
	public function test_accessors_distinguish_present_and_missing_values( string $accessor, object $charge, $expected, ?string $event_api_version = null ): void {
		$result = WC_Stripe_Fraud_Risk_Result::create_from_charge( $charge, $event_api_version );
		$getter = 'get_' . $accessor;
		$has    = 'has_' . $accessor;

		$this->assertEquals( $expected, $result->$getter() );
		$this->assertTrue( $result->$has() );

		$missing = WC_Stripe_Fraud_Risk_Result::create_from_charge( (object) [] );
		$this->assertSame( 'charge_id' === $accessor ? '' : null, $missing->$getter() );
		$this->assertFalse( $missing->$has() );
	}

	/**
	 * @dataProvider provide_risk_accessor_values
	 * @param string      $accessor Accessor for the field under test.
	 * @param object      $charge Charge containing the value.
	 * @param mixed       $expected Expected value exposed by the getter.
	 * @param string|null $event_api_version Version supplied separately from the charge.
	 */
	public function test_serialization_round_trip_preserves_risk_data( string $accessor, object $charge, $expected, ?string $event_api_version = null ): void {
		$result = WC_Stripe_Fraud_Risk_Result::create_from_charge( $charge, $event_api_version );
		$json   = WC_Stripe_Fraud_Risk_Result::serialize( $result );

		$this->assertJson( $json );
		$this->assertObjectHasProperty( 'charge_id', json_decode( $json ) );
		$restored = WC_Stripe_Fraud_Risk_Result::unserialize( $json );
		$this->assertNotSame( $result, $restored );
		$this->assertEquals( $result, $restored );
		$this->assertEquals( $expected, $restored->{'get_' . $accessor}() );
	}

	public function test_serialization_preserves_nulls_expanded_objects_and_unicode(): void {
		$result = WC_Stripe_Fraud_Risk_Result::create_from_charge(
			(object) [
				'id'            => 'ch_serialized_result',
				'outcome'       => (object) [
					'risk_score'     => 0,
					'seller_message' => 'Vérification terminée — 決済',
					'rule'           => (object) [ 'id' => 'rule_serialized' ],
				],
				'fraud_details' => (object) [],
				'review'        => (object) [
					'id'   => 'prv_serialized',
					'open' => false,
				],
			]
		);

		$json = WC_Stripe_Fraud_Risk_Result::serialize( $result );
		$data = json_decode( $json );
		$this->assertSame( 'ch_serialized_result', $data->charge_id );
		$this->assertNull( $data->event_api_version );
		$this->assertNull( $data->payment_method_details );
		$this->assertSame( 0, $data->outcome->risk_score );
		$this->assertFalse( $data->review->open );
		$this->assertEquals( $result, WC_Stripe_Fraud_Risk_Result::unserialize( $json ) );
	}

	/**
	 * A malformed optional field must not prevent valid risk data from being stored and read.
	 *
	 * @dataProvider provide_malformed_charge_fields
	 * @param array $fields Optional charge fields with incompatible values.
	 */
	public function test_malformed_charge_fields_do_not_discard_valid_risk_data( array $fields ): void {
		$charge = (object) ( $fields + [
			'id'      => 'ch_malformed_optional_fields',
			'outcome' => (object) [ 'risk_level' => 'highest' ],
		] );
		$result = WC_Stripe_Fraud_Risk_Result::create_from_charge( $charge );

		$json = WC_Stripe_Fraud_Risk_Result::serialize( $result );
		$this->assertNotNull( $json );

		$restored = WC_Stripe_Fraud_Risk_Result::unserialize( $json );
		$this->assertNotNull( $restored );
		$this->assertNull( $restored->get_fraud_details() );
		$this->assertNull( $restored->get_review() );
		$this->assertSame( 'highest', $restored->get_risk_level() );
	}

	public function provide_malformed_charge_fields(): array {
		return [
			'boolean fraud details' => [ [ 'fraud_details' => false ] ],
			'array fraud details'   => [ [ 'fraud_details' => [] ] ],
			'integer review'        => [ [ 'review' => 42 ] ],
		];
	}

	public function test_serialize_returns_null_for_recursive_data(): void {
		$fraud_details         = new stdClass();
		$fraud_details->report = $fraud_details;
		$result                = WC_Stripe_Fraud_Risk_Result::create_from_charge( (object) [ 'fraud_details' => $fraud_details ] );

		$this->assertNull( WC_Stripe_Fraud_Risk_Result::serialize( $result ) );
	}

	public function test_unserialize_missing_optional_fields_uses_defaults(): void {
		$result = WC_Stripe_Fraud_Risk_Result::unserialize( '{"charge_id":"ch_minimal_result"}' );

		$this->assertSame( 'ch_minimal_result', $result->get_charge_id() );
		$this->assertFalse( $result->has_event_api_version() );
		$this->assertFalse( $result->has_outcome() );
		$this->assertFalse( $result->has_fraud_details() );
		$this->assertFalse( $result->has_review() );
		$this->assertFalse( $result->has_payment_method_details() );
	}

	/**
	 * @dataProvider provide_invalid_serialized_results
	 * @param string $json Invalid JSON or incompatible result data.
	 */
	public function test_unserialize_returns_null_for_invalid_data( string $json ): void {
		$this->assertNull( WC_Stripe_Fraud_Risk_Result::unserialize( $json ) );
	}

	public function provide_invalid_serialized_results(): array {
		return [
			'malformed JSON'            => [ '{' ],
			'null'                      => [ 'null' ],
			'array'                     => [ '[]' ],
			'scalar'                    => [ '42' ],
			'invalid charge ID'         => [ '{"charge_id":42}' ],
			'invalid event version'     => [ '{"event_api_version":[]}' ],
			'invalid outcome'           => [ '{"outcome":[]}' ],
			'invalid risk level'        => [ '{"outcome":{"risk_level":[]}}' ],
			'invalid risk score'        => [ '{"outcome":{"risk_score":"42"}}' ],
			'invalid outcome rule'      => [ '{"outcome":{"rule":false}}' ],
			'invalid network code'      => [ '{"outcome":{"network_decline_code":5}}' ],
			'invalid fraud reports'     => [ '{"fraud_details":false}' ],
			'invalid Stripe report'     => [ '{"fraud_details":{"stripe_report":[]}}' ],
			'invalid user report'       => [ '{"fraud_details":{"user_report":{}}}' ],
			'invalid method data'       => [ '{"payment_method_details":"card"}' ],
			'invalid card data'         => [ '{"payment_method_details":{"card":[]}}' ],
			'invalid card checks'       => [ '{"payment_method_details":{"card":{"checks":[]}}}' ],
			'invalid card check value'  => [ '{"payment_method_details":{"card":{"checks":{"cvc_check":false}}}}' ],
			'invalid 3DS data'          => [ '{"payment_method_details":{"card":{"three_d_secure":[]}}}' ],
			'invalid 3DS result'        => [ '{"payment_method_details":{"card":{"three_d_secure":{"result":[]}}}}' ],
			'invalid 3DS result reason' => [ '{"payment_method_details":{"card":{"three_d_secure":{"result_reason":42}}}}' ],
			'invalid review'            => [ '{"review":42}' ],
		];
	}

	public function test_unserialize_accepts_valid_and_null_nested_values(): void {
		$result = WC_Stripe_Fraud_Risk_Result::unserialize(
			'{"outcome":{"risk_level":null,"risk_score":0,"rule":{"id":"rule_test"}},'
			. '"fraud_details":{"stripe_report":null,"user_report":"fraudulent"},'
			. '"payment_method_details":{"card":{"checks":{"cvc_check":null},"three_d_secure":{"result":"authenticated","result_reason":null}}}}'
		);

		$this->assertNotNull( $result );
		$this->assertNull( $result->get_risk_level() );
		$this->assertSame( 0, $result->get_risk_score() );
		$this->assertEquals( (object) [ 'id' => 'rule_test' ], $result->get_outcome_rule() );
		$this->assertNull( $result->get_stripe_risk_report() );
		$this->assertSame( 'fraudulent', $result->get_user_risk_report() );
		$this->assertNull( $result->get_card_cvc_check() );
		$this->assertSame( 'authenticated', $result->get_card_three_d_secure_result() );
	}

	/**
	 * @dataProvider provide_risk_validation_fields
	 * @param array $fields Charge fields contributing to the risk assessment.
	 * @param bool  $has_risk Whether at least one risk indicator is present.
	 */
	public function test_get_adverse_fraud_and_risk_flags( array $fields, bool $has_risk ): void {
		$result = WC_Stripe_Fraud_Risk_Result::create_from_charge( (object) $fields );

		$this->assertSame( $has_risk ? $result : null, $result->get_adverse_fraud_and_risk_flags() );
	}

	public function provide_risk_validation_fields(): array {
		return [
			'elevated risk'                             => [
				[ 'outcome' => (object) [ 'risk_level' => 'elevated' ] ],
				true,
			],
			'highest risk'                              => [
				[ 'outcome' => (object) [ 'risk_level' => 'highest' ] ],
				true,
			],
			'Stripe fraud report'                       => [
				[ 'fraud_details' => (object) [ 'stripe_report' => 'fraudulent' ] ],
				true,
			],
			'user fraud report'                         => [
				[ 'fraud_details' => (object) [ 'user_report' => 'fraudulent' ] ],
				true,
			],
			'failed CVC check'                          => [
				[
					'payment_method_details' => (object) [
						'card' => (object) [ 'checks' => (object) [ 'cvc_check' => 'fail' ] ],
					],
				],
				true,
			],
			'failed address line check'                 => [
				[
					'payment_method_details' => (object) [
						'card' => (object) [ 'checks' => (object) [ 'address_line1_check' => 'fail' ] ],
					],
				],
				true,
			],
			'failed postal code check'                  => [
				[
					'payment_method_details' => (object) [
						'card' => (object) [ 'checks' => (object) [ 'address_postal_code_check' => 'fail' ] ],
					],
				],
				true,
			],
			'failed 3DS authentication'                 => [
				[
					'payment_method_details' => (object) [
						'card' => (object) [ 'three_d_secure' => (object) [ 'result' => 'failed' ] ],
					],
				],
				true,
			],
			'no risk data'                              => [ [], false ],
			'normal risk'                               => [
				[
					'outcome' => (object) [
						'risk_level' => 'normal',
						'risk_score' => 0,
					],
				],
				false,
			],
			'unknown risk'                              => [
				[ 'outcome' => (object) [ 'risk_level' => 'unknown' ] ],
				false,
			],
			'risk score alone'                          => [
				[ 'outcome' => (object) [ 'risk_score' => 99 ] ],
				false,
			],
			'safe user report'                          => [
				[ 'fraud_details' => (object) [ 'user_report' => 'safe' ] ],
				false,
			],
			'passing card checks and authenticated 3DS' => [
				[
					'payment_method_details' => (object) [
						'card' => (object) [
							'checks'         => (object) [
								'cvc_check'                 => 'pass',
								'address_line1_check'       => 'unavailable',
								'address_postal_code_check' => 'pass',
							],
							'three_d_secure' => (object) [ 'result' => 'authenticated' ],
						],
					],
				],
				false,
			],
			'review reference alone'                    => [ [ 'review' => 'prv_test' ], false ],
		];
	}

	public function provide_risk_accessor_values(): array {
		return [
			'charge ID'                      => [ 'charge_id', (object) [ 'id' => 'ch_risk_accessor' ], 'ch_risk_accessor' ],
			'event API version'              => [ 'event_api_version', (object) [], '2020-08-27', '2020-08-27' ],
			'outcome'                        => [
				'outcome',
				(object) [ 'outcome' => (object) [ 'risk_level' => 'highest' ] ],
				(object) [
					'risk_level'           => 'highest',
					'risk_score'           => null,
					'type'                 => null,
					'reason'               => null,
					'rule'                 => null,
					'seller_message'       => null,
					'network_status'       => null,
					'advice_code'          => null,
					'network_advice_code'  => null,
					'network_decline_code' => null,
				],
			],
			'fraud_details'                  => [ 'fraud_details', (object) [ 'fraud_details' => (object) [ 'stripe_report' => 'fraudulent' ] ], (object) [ 'stripe_report' => 'fraudulent' ] ],
			'review'                         => [ 'review', (object) [ 'review' => 'prv_risk_accessor' ], 'prv_risk_accessor' ],
			'payment_method_details'         => [
				'payment_method_details',
				(object) [
					'payment_method_details' => (object) [
						'card' => (object) [
							'checks'         => null,
							'three_d_secure' => null,
						],
					],
				],
				(object) [
					'card' => (object) [
						'checks'         => null,
						'three_d_secure' => null,
					],
				],
			],
			'risk_level'                     => [ 'risk_level', (object) [ 'outcome' => (object) [ 'risk_level' => 'highest' ] ], 'highest' ],
			'risk_score'                     => [ 'risk_score', (object) [ 'outcome' => (object) [ 'risk_score' => 0 ] ], 0 ],
			'outcome_type'                   => [ 'outcome_type', (object) [ 'outcome' => (object) [ 'type' => 'blocked' ] ], 'blocked' ],
			'outcome_reason'                 => [ 'outcome_reason', (object) [ 'outcome' => (object) [ 'reason' => 'highest_risk_level' ] ], 'highest_risk_level' ],
			'outcome_rule'                   => [ 'outcome_rule', (object) [ 'outcome' => (object) [ 'rule' => 'block_if_high_risk' ] ], 'block_if_high_risk' ],
			'seller_message'                 => [ 'seller_message', (object) [ 'outcome' => (object) [ 'seller_message' => 'Stripe blocked this payment as too risky.' ] ], 'Stripe blocked this payment as too risky.' ],
			'network_status'                 => [ 'network_status', (object) [ 'outcome' => (object) [ 'network_status' => 'not_sent_to_network' ] ], 'not_sent_to_network' ],
			'advice_code'                    => [ 'advice_code', (object) [ 'outcome' => (object) [ 'advice_code' => 'do_not_try_again' ] ], 'do_not_try_again' ],
			'network_advice_code'            => [ 'network_advice_code', (object) [ 'outcome' => (object) [ 'network_advice_code' => '03' ] ], '03' ],
			'network_decline_code'           => [ 'network_decline_code', (object) [ 'outcome' => (object) [ 'network_decline_code' => '05' ] ], '05' ],
			'stripe_risk_report'             => [ 'stripe_risk_report', (object) [ 'fraud_details' => (object) [ 'stripe_report' => 'fraudulent' ] ], 'fraudulent' ],
			'user_risk_report'               => [ 'user_risk_report', (object) [ 'fraud_details' => (object) [ 'user_report' => 'safe' ] ], 'safe' ],
			'card_checks'                    => [ 'card_checks', (object) [ 'payment_method_details' => (object) [ 'card' => (object) [ 'checks' => (object) [ 'cvc_check' => 'fail' ] ] ] ], (object) [ 'cvc_check' => 'fail' ] ],
			'card_cvc_check'                 => [ 'card_cvc_check', (object) [ 'payment_method_details' => (object) [ 'card' => (object) [ 'checks' => (object) [ 'cvc_check' => 'fail' ] ] ] ], 'fail' ],
			'card_address_line1_check'       => [ 'card_address_line1_check', (object) [ 'payment_method_details' => (object) [ 'card' => (object) [ 'checks' => (object) [ 'address_line1_check' => 'pass' ] ] ] ], 'pass' ],
			'card_address_postal_code_check' => [ 'card_address_postal_code_check', (object) [ 'payment_method_details' => (object) [ 'card' => (object) [ 'checks' => (object) [ 'address_postal_code_check' => 'unavailable' ] ] ] ], 'unavailable' ],
			'card_three_d_secure'            => [ 'card_three_d_secure', (object) [ 'payment_method_details' => (object) [ 'card' => (object) [ 'three_d_secure' => (object) [ 'result' => 'authenticated' ] ] ] ], (object) [ 'result' => 'authenticated' ] ],
			'card_three_d_secure_result'     => [ 'card_three_d_secure_result', (object) [ 'payment_method_details' => (object) [ 'card' => (object) [ 'three_d_secure' => (object) [ 'result' => 'failed' ] ] ] ], 'failed' ],
		];
	}
}
