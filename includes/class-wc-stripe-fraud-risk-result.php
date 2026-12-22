<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Fraud and risk data associated with a Stripe charge.
 *
 * @since x.x.x
 */
class WC_Stripe_Fraud_Risk_Result {
	/**
	 * Stripe charge ID.
	 *
	 * @since x.x.x
	 * @var string
	 */
	protected string $charge_id = '';

	/**
	 * Stripe payment intent ID.
	 *
	 * @since x.x.x
	 * @var string
	 */
	protected string $payment_intent_id = '';

	/**
	 * Stripe charge created timestamp.
	 *
	 * @since x.x.x
	 * @var int
	 */
	protected int $charge_created = 0;

	/**
	 * API version used to render the source webhook event, if available.
	 *
	 * @since x.x.x
	 * @var string|null
	 */
	protected ?string $event_api_version = null;

	/**
	 * Stripe's payment outcome and risk assessment.
	 *
	 * @since x.x.x
	 * @var StdClass|null
	 */
	protected ?StdClass $outcome = null;

	/**
	 * Fraud reports associated with the charge.
	 *
	 * @since x.x.x
	 * @var StdClass|null
	 */
	protected ?StdClass $fraud_details = null;

	/**
	 * Radar review ID or expanded review object.
	 *
	 * @since x.x.x
	 * @var string|StdClass|null
	 */
	protected $review = null;

	/**
	 * Card verification checks and 3DS authentication details.
	 *
	 * @since x.x.x
	 * @var StdClass|null
	 */
	protected ?StdClass $payment_method_details = null;

	/**
	 * Creates a fraud and risk result from a Stripe API charge.
	 *
	 * @since x.x.x
	 * @param StdClass      $charge            The charge returned by Stripe.
	 * @param string|null $event_api_version API version used to render the source webhook event, if available.
	 * @return self
	 */
	public static function create_from_charge( StdClass $charge, ?string $event_api_version = null ): self {
		$fraud_details = $charge->fraud_details ?? null;
		$review        = $charge->review ?? null;

		$result                    = new self();
		$result->charge_id         = (string) ( $charge->id ?? '' );
		$result->payment_intent_id = (string) ( $charge->payment_intent ?? '' );
		$result->charge_created    = (int) ( $charge->created ?? 0 );
		$result->event_api_version = $event_api_version;
		$result->fraud_details     = is_object( $fraud_details ) ? $fraud_details : null; // @phpstan-ignore assign.propertyType (Stripe JSON fraud details decode as stdClass.)
		$result->review            = ( is_string( $review ) || is_object( $review ) ) ? $review : null; // @phpstan-ignore assign.propertyType (Expanded Stripe JSON reviews decode as stdClass.)

		$outcome = $charge->outcome ?? null;
		if ( is_object( $outcome ) ) {
			$result->outcome = (object) [
				'risk_level'           => $outcome->risk_level ?? null,
				'risk_score'           => $outcome->risk_score ?? null,
				'type'                 => $outcome->type ?? null,
				'reason'               => $outcome->reason ?? null,
				'rule'                 => $outcome->rule ?? null,
				'seller_message'       => $outcome->seller_message ?? null,
				'network_status'       => $outcome->network_status ?? null,
				'advice_code'          => $outcome->advice_code ?? null,
				'network_advice_code'  => $outcome->network_advice_code ?? null,
				'network_decline_code' => $outcome->network_decline_code ?? null,
			];
		}

		$card = $charge->payment_method_details->card ?? null;
		if ( is_object( $card ) ) {
			$result->payment_method_details = (object) [
				'card' => (object) [
					'checks'         => $card->checks ?? null,
					'three_d_secure' => $card->three_d_secure ?? null,
				],
			];
		}

		return $result;
	}

	/**
	 * Encodes the result's protected data as JSON.
	 *
	 * @since x.x.x
	 * @param self $result The fraud and risk result.
	 * @return string|null JSON encoded data, or null when encoding fails.
	 */
	public static function serialize( self $result ): ?string {
		$json = wp_json_encode(
			[
				'charge_id'              => $result->charge_id,
				'payment_intent_id'      => $result->payment_intent_id,
				'charge_created'         => $result->charge_created,
				'event_api_version'      => $result->event_api_version,
				'outcome'                => $result->outcome,
				'fraud_details'          => $result->fraud_details,
				'review'                 => $result->review,
				'payment_method_details' => $result->payment_method_details,
			]
		);

		if ( false === $json ) {
			return null;
		}

		return $json;
	}

	/**
	 * Creates a result from its JSON representation.
	 *
	 * @since x.x.x
	 * @param string $json The JSON encoded fraud and risk result.
	 * @return self|null The restored result, or null when the JSON contains invalid result data.
	 */
	public static function unserialize( string $json ): ?self {
		$data = json_decode( $json );
		if ( ! is_object( $data ) ) {
			return null;
		}

		foreach ( [ 'charge_id', 'payment_intent_id', 'event_api_version' ] as $field ) {
			if ( isset( $data->$field ) && ! is_string( $data->$field ) ) {
				return null;
			}
		}

		foreach ( [ 'outcome', 'fraud_details', 'payment_method_details' ] as $field ) {
			if ( isset( $data->$field ) && ! is_object( $data->$field ) ) {
				return null;
			}
		}

		if ( isset( $data->review ) && ! is_string( $data->review ) && ! is_object( $data->review ) ) {
			return null;
		}

		if ( isset( $data->charge_created ) && ! is_int( $data->charge_created ) ) {
			return null;
		}

		$outcome = $data->outcome ?? null;
		if ( ! self::has_valid_optional_strings(
			$outcome,
			[ 'risk_level', 'type', 'reason', 'seller_message', 'network_status', 'advice_code', 'network_advice_code', 'network_decline_code' ]
		) ) {
			return null;
		}

		if ( isset( $outcome->risk_score ) && ! is_int( $outcome->risk_score ) ) {
			return null;
		}

		if ( isset( $outcome->rule ) && ! is_string( $outcome->rule ) && ! is_object( $outcome->rule ) ) {
			return null;
		}

		if ( ! self::has_valid_optional_strings( $data->fraud_details ?? null, [ 'stripe_report', 'user_report' ] ) ) {
			return null;
		}

		$card = $data->payment_method_details->card ?? null;
		if ( null !== $card && ! is_object( $card ) ) {
			return null;
		}

		foreach ( [ 'checks', 'three_d_secure' ] as $field ) {
			if ( isset( $card->$field ) && ! is_object( $card->$field ) ) {
				return null;
			}
		}

		if ( ! self::has_valid_optional_strings( $card->checks ?? null, [ 'cvc_check', 'address_line1_check', 'address_postal_code_check' ] ) ) {
			return null;
		}

		if ( ! self::has_valid_optional_strings(
			$card->three_d_secure ?? null,
			[ 'authentication_flow', 'electronic_commerce_indicator', 'exemption_indicator', 'result', 'result_reason', 'transaction_id', 'version' ]
		) ) {
			return null;
		}

		$charge = (object) [
			'id'                     => $data->charge_id ?? '',
			'payment_intent'         => $data->payment_intent_id ?? '',
			'created'                => $data->charge_created ?? 0,
			'outcome'                => $data->outcome ?? null,
			'fraud_details'          => $data->fraud_details ?? null,
			'review'                 => $data->review ?? null,
			'payment_method_details' => $data->payment_method_details ?? null,
		];

		return self::create_from_charge( $charge, $data->event_api_version ?? null );
	}

	/**
	 * Checks known string fields without rejecting missing or null values.
	 *
	 * @since x.x.x
	 * @param object|null $data Optional stored data.
	 * @param string[]    $fields Fields to validate.
	 * @return bool Whether every present, non-null field is a string.
	 */
	private static function has_valid_optional_strings( ?object $data, array $fields ): bool {
		foreach ( $fields as $field ) {
			if ( isset( $data->$field ) && ! is_string( $data->$field ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Returns the Stripe charge ID.
	 *
	 * @since x.x.x
	 * @return string
	 */
	public function get_charge_id(): string {
		return $this->charge_id;
	}

	/**
	 * Whether the Stripe charge ID is available.
	 *
	 * @since x.x.x
	 * @return bool
	 */
	public function has_charge_id(): bool {
		return '' !== $this->get_charge_id();
	}

	/**
	 * Returns the Stripe payment intent ID.
	 *
	 * @since x.x.x
	 * @return string
	 */
	public function get_payment_intent_id(): string {
		return $this->payment_intent_id;
	}

	/**
	 * Returns the Stripe charge created timestamp.
	 *
	 * @since x.x.x
	 * @return int
	 */
	public function get_charge_created(): int {
		return $this->charge_created;
	}

	/**
	 * Returns the source event API version.
	 *
	 * @since x.x.x
	 * @return string|null
	 */
	public function get_event_api_version(): ?string {
		return $this->event_api_version;
	}

	/**
	 * Whether the source event API version is available.
	 *
	 * @since x.x.x
	 * @return bool
	 */
	public function has_event_api_version(): bool {
		return null !== $this->get_event_api_version();
	}

	/**
	 * Returns the Radar review.
	 *
	 * @since x.x.x
	 * @return string|StdClass|null
	 */
	public function get_review() {
		return $this->review;
	}

	/**
	 * Whether the Radar review is available.
	 *
	 * @since x.x.x
	 * @return bool
	 */
	public function has_review(): bool {
		return null !== $this->get_review();
	}


	/**
	 * Returns the risk-related payment method details.
	 *
	 * @since x.x.x
	 * @return StdClass|null
	 */
	public function get_payment_method_details(): ?object {
		return $this->payment_method_details;
	}

	/**
	 * Whether the risk-related payment method details is available.
	 *
	 * @since x.x.x
	 * @return bool
	 */
	public function has_payment_method_details(): bool {
		return null !== $this->get_payment_method_details();
	}


	/**
	 * Returns the risk level.
	 *
	 * @since x.x.x
	 * @return string|null
	 */
	public function get_risk_level(): ?string {
		return $this->outcome->risk_level ?? null;
	}

	/**
	 * Whether the risk level is available.
	 *
	 * @since x.x.x
	 * @return bool
	 */
	public function has_risk_level(): bool {
		return null !== $this->get_risk_level();
	}


	/**
	 * Returns the risk score.
	 *
	 * @since x.x.x
	 * @return int|null
	 */
	public function get_risk_score(): ?int {
		return $this->outcome->risk_score ?? null;
	}

	/**
	 * Whether the risk score is available.
	 *
	 * @since x.x.x
	 * @return bool
	 */
	public function has_risk_score(): bool {
		return null !== $this->get_risk_score();
	}


	/**
	 * Returns the outcome type.
	 *
	 * @since x.x.x
	 * @return string|null
	 */
	public function get_outcome_type(): ?string {
		return $this->outcome->type ?? null;
	}

	/**
	 * Whether the outcome type is available.
	 *
	 * @since x.x.x
	 * @return bool
	 */
	public function has_outcome_type(): bool {
		return null !== $this->get_outcome_type();
	}


	/**
	 * Returns the outcome reason.
	 *
	 * @since x.x.x
	 * @return string|null
	 */
	public function get_outcome_reason(): ?string {
		return $this->outcome->reason ?? null;
	}

	/**
	 * Whether the outcome reason is available.
	 *
	 * @since x.x.x
	 * @return bool
	 */
	public function has_outcome_reason(): bool {
		return null !== $this->get_outcome_reason();
	}


	/**
	 * Returns the matching Radar rule.
	 *
	 * @since x.x.x
	 * @return string|StdClass|null
	 */
	public function get_outcome_rule() {
		return $this->outcome->rule ?? null;
	}

	/**
	 * Whether the matching Radar rule is available.
	 *
	 * @since x.x.x
	 * @return bool
	 */
	public function has_outcome_rule(): bool {
		return null !== $this->get_outcome_rule();
	}


	/**
	 * Returns the seller message.
	 *
	 * @since x.x.x
	 * @return string|null
	 */
	public function get_seller_message(): ?string {
		return $this->outcome->seller_message ?? null;
	}

	/**
	 * Whether the seller message is available.
	 *
	 * @since x.x.x
	 * @return bool
	 */
	public function has_seller_message(): bool {
		return null !== $this->get_seller_message();
	}


	/**
	 * Returns the network status.
	 *
	 * @since x.x.x
	 * @return string|null
	 */
	public function get_network_status(): ?string {
		return $this->outcome->network_status ?? null;
	}

	/**
	 * Whether the network status is available.
	 *
	 * @since x.x.x
	 * @return bool
	 */
	public function has_network_status(): bool {
		return null !== $this->get_network_status();
	}


	/**
	 * Returns the advice code.
	 *
	 * @since x.x.x
	 * @return string|null
	 */
	public function get_advice_code(): ?string {
		return $this->outcome->advice_code ?? null;
	}

	/**
	 * Whether the advice code is available.
	 *
	 * @since x.x.x
	 * @return bool
	 */
	public function has_advice_code(): bool {
		return null !== $this->get_advice_code();
	}


	/**
	 * Returns the network advice code.
	 *
	 * @since x.x.x
	 * @return string|null
	 */
	public function get_network_advice_code(): ?string {
		return $this->outcome->network_advice_code ?? null;
	}

	/**
	 * Whether the network advice code is available.
	 *
	 * @since x.x.x
	 * @return bool
	 */
	public function has_network_advice_code(): bool {
		return null !== $this->get_network_advice_code();
	}


	/**
	 * Returns the network decline code.
	 *
	 * @since x.x.x
	 * @return string|null
	 */
	public function get_network_decline_code(): ?string {
		return $this->outcome->network_decline_code ?? null;
	}

	/**
	 * Whether the network decline code is available.
	 *
	 * @since x.x.x
	 * @return bool
	 */
	public function has_network_decline_code(): bool {
		return null !== $this->get_network_decline_code();
	}


	/**
	 * Returns the Stripe fraud report.
	 *
	 * @since x.x.x
	 * @return string|null
	 */
	public function get_stripe_risk_report(): ?string {
		return $this->fraud_details->stripe_report ?? null;
	}

	/**
	 * Whether the Stripe fraud report is available.
	 *
	 * @since x.x.x
	 * @return bool
	 */
	public function has_stripe_risk_report(): bool {
		return null !== $this->get_stripe_risk_report();
	}


	/**
	 * Returns the user fraud report.
	 *
	 * @since x.x.x
	 * @return string|null
	 */
	public function get_user_risk_report(): ?string {
		return $this->fraud_details->user_report ?? null;
	}

	/**
	 * Whether the user fraud report is available.
	 *
	 * @since x.x.x
	 * @return bool
	 */
	public function has_user_risk_report(): bool {
		return null !== $this->get_user_risk_report();
	}


	/**
	 * Returns the card verification checks.
	 *
	 * @since x.x.x
	 * @return StdClass|null
	 */
	public function get_card_checks(): ?StdClass {
		return $this->payment_method_details->card->checks ?? null;
	}

	/**
	 * Whether the card verification checks is available.
	 *
	 * @since x.x.x
	 * @return bool
	 */
	public function has_card_checks(): bool {
		return null !== $this->get_card_checks();
	}


	/**
	 * Returns the card CVC check.
	 *
	 * @since x.x.x
	 * @return string|null
	 */
	public function get_card_cvc_check(): ?string {
		return $this->payment_method_details->card->checks->cvc_check ?? null;
	}

	/**
	 * Whether the card CVC check is available.
	 *
	 * @since x.x.x
	 * @return bool
	 */
	public function has_card_cvc_check(): bool {
		return null !== $this->get_card_cvc_check();
	}


	/**
	 * Returns the card address line check.
	 *
	 * @since x.x.x
	 * @return string|null
	 */
	public function get_card_address_line1_check(): ?string {
		return $this->payment_method_details->card->checks->address_line1_check ?? null;
	}

	/**
	 * Whether the card address line check is available.
	 *
	 * @since x.x.x
	 * @return bool
	 */
	public function has_card_address_line1_check(): bool {
		return null !== $this->get_card_address_line1_check();
	}


	/**
	 * Returns the card postal code check.
	 *
	 * @since x.x.x
	 * @return string|null
	 */
	public function get_card_address_postal_code_check(): ?string {
		return $this->payment_method_details->card->checks->address_postal_code_check ?? null;
	}

	/**
	 * Whether the card postal code check is available.
	 *
	 * @since x.x.x
	 * @return bool
	 */
	public function has_card_address_postal_code_check(): bool {
		return null !== $this->get_card_address_postal_code_check();
	}


	/**
	 * Returns the 3DS authentication details.
	 *
	 * @since x.x.x
	 * @return StdClass|null
	 */
	public function get_card_three_d_secure(): ?StdClass {
		return $this->payment_method_details->card->three_d_secure ?? null;
	}

	/**
	 * Whether the 3DS authentication details is available.
	 *
	 * @since x.x.x
	 * @return bool
	 */
	public function has_card_three_d_secure(): bool {
		return null !== $this->get_card_three_d_secure();
	}


	/**
	 * Returns the 3DS authentication result.
	 *
	 * @since x.x.x
	 * @return string|null
	 */
	public function get_card_three_d_secure_result(): ?string {
		return $this->payment_method_details->card->three_d_secure->result ?? null;
	}

	/**
	 * Whether the 3DS authentication result is available.
	 *
	 * @since x.x.x
	 * @return bool
	 */
	public function has_card_three_d_secure_result(): bool {
		return null !== $this->get_card_three_d_secure_result();
	}

	/**
	 * Returns this result when at least one fraud or risk indicator is present.
	 *
	 * @since x.x.x
	 * @return bool
	 */
	public function has_adverse_fraud_and_risk_flags(): bool {
		$check = $this->get_risk_level();

		if ( ! is_null( $check ) && ( 'elevated' === $check || 'highest' === $check ) ) {
			return true;
		}

		if ( 'fraudulent' === $this->get_stripe_risk_report() || 'fraudulent' === $this->get_user_risk_report() ) {
			return true;
		}

		$check = $this->get_card_cvc_check();

		if ( ! is_null( $check ) && 'fail' === $check ) {
			return true;
		}

		$check = $this->get_card_address_line1_check();

		if ( ! is_null( $check ) && 'fail' === $check ) {
			return true;
		}

		$check = $this->get_card_address_postal_code_check();

		if ( ! is_null( $check ) && 'fail' === $check ) {
			return true;
		}

		$check = $this->get_card_three_d_secure_result();

		if ( ! is_null( $check ) && 'failed' === $check ) {
			return true;
		}

		return false;
	}
}
