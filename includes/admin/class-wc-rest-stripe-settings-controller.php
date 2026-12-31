<?php
/**
 * Class WC_REST_Stripe_Settings_Controller
 */

defined( 'ABSPATH' ) || exit;

/**
 * REST controller for settings.
 */
class WC_REST_Stripe_Settings_Controller extends WC_Stripe_REST_Base_Controller {

	/**
	 * Endpoint path.
	 *
	 * @var string
	 */
	protected $rest_base = 'wc_stripe/settings';

	/**
	 * Stripe payment gateway.
	 *
	 * @var WC_Stripe_UPE_Payment_Gateway
	 */
	private $gateway;

	/**
	 * Constructor.
	 *
	 * @param WC_Stripe_UPE_Payment_Gateway $gateway Stripe payment gateway.
	 */
	public function __construct( WC_Stripe_UPE_Payment_Gateway $gateway ) {
		$this->gateway = $gateway;
	}

	/**
	 * Configure REST API routes.
	 *
	 * @return void
	 */
	public function register_routes() {
		$form_fields = $this->gateway->get_form_fields();

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base,
			[
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => [ $this, 'get_settings' ],
				'permission_callback' => [ $this, 'check_permission' ],
			]
		);
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base,
			[
				'methods'             => WP_REST_Server::EDITABLE,
				'callback'            => [ $this, 'update_settings' ],
				'permission_callback' => [ $this, 'check_permission' ],
				'args'                => [
					'is_stripe_enabled'                     => [
						'description'       => __( 'If Stripe should be enabled.', 'woocommerce-gateway-stripe' ),
						'type'              => 'boolean',
						'validate_callback' => 'rest_validate_request_arg',
					],
					'is_test_mode_enabled'                  => [
						'description'       => __( 'Stripe test mode setting.', 'woocommerce-gateway-stripe' ),
						'type'              => 'boolean',
						'validate_callback' => 'rest_validate_request_arg',
					],
					'enabled_payment_method_ids'            => [
						'description'       => __( 'Payment method IDs that should be enabled. Other methods will be disabled.', 'woocommerce-gateway-stripe' ),
						'type'              => 'array',
						'items'             => [
							'type' => 'string',
							'enum' => $this->gateway->get_upe_available_payment_methods(),
						],
						'validate_callback' => 'rest_validate_request_arg',
					],
					'is_oc_enabled'                         => [
						'description'       => __( 'If Optimized Checkout should be enabled.', 'woocommerce-gateway-stripe' ),
						'type'              => 'boolean',
						'validate_callback' => 'rest_validate_request_arg',
					],
					'is_ap_enabled'                         => [
						'description'       => __( 'If Adaptive Pricing should be enabled.', 'woocommerce-gateway-stripe' ),
						'type'              => 'boolean',
						'validate_callback' => 'rest_validate_request_arg',
					],
					'oc_layout'                             => [
						'description'       => __( 'The Optimized Checkout layout (accordion or tabs).', 'woocommerce-gateway-stripe' ),
						'type'              => 'string',
						'enum'              => array_keys( $form_fields['optimized_checkout_layout']['options'] ?? [] ),
						'validate_callback' => 'rest_validate_request_arg',
					],
					'amazon_pay_button_locations'           => [
						'description'       => __( 'Express checkout locations that should be enabled.', 'woocommerce-gateway-stripe' ),
						'type'              => 'array',
						'items'             => [
							'type' => 'string',
							'enum' => array_keys( $form_fields['amazon_pay_button_locations']['options'] ?? [] ),
						],
						'validate_callback' => 'rest_validate_request_arg',
					],
					'link_button_locations'                 => [
						'description'       => __( 'Link by Stripe button locations that should be enabled.', 'woocommerce-gateway-stripe' ),
						'type'              => 'array',
						'items'             => [
							'type' => 'string',
							'enum' => array_keys( $form_fields['link_button_locations']['options'] ?? [] ),
						],
						'validate_callback' => 'rest_validate_request_arg',
					],
					'is_apple_pay_enabled'                  => [
						'description'       => __( 'Apple Pay enabled. Honored when uses_wallet_fields is true or the combined enable field is absent. With sync enabled, also requires enabled_payment_method_ids and is_upe_enabled.', 'woocommerce-gateway-stripe' ),
						'type'              => 'boolean',
						'validate_callback' => 'rest_validate_request_arg',
					],
					'apple_pay_button_locations'            => [
						'description'       => __( 'Apple Pay locations. Honored when uses_wallet_fields is true or the combined locations field is absent.', 'woocommerce-gateway-stripe' ),
						'type'              => 'array',
						'items'             => [
							'type' => 'string',
							'enum' => array_keys( $form_fields['express_checkout_button_locations']['options'] ?? [] ),
						],
						'validate_callback' => 'rest_validate_request_arg',
					],
					'is_google_pay_enabled'                 => [
						'description'       => __( 'Google Pay enabled. Honored when uses_wallet_fields is true or the combined enable field is absent. With sync enabled, also requires enabled_payment_method_ids and is_upe_enabled.', 'woocommerce-gateway-stripe' ),
						'type'              => 'boolean',
						'validate_callback' => 'rest_validate_request_arg',
					],
					'google_pay_button_locations'           => [
						'description'       => __( 'Google Pay locations. Honored when uses_wallet_fields is true or the combined locations field is absent.', 'woocommerce-gateway-stripe' ),
						'type'              => 'array',
						'items'             => [
							'type' => 'string',
							'enum' => array_keys( $form_fields['express_checkout_button_locations']['options'] ?? [] ),
						],
						'validate_callback' => 'rest_validate_request_arg',
					],
					'uses_wallet_fields'                    => [
						'description'       => __( 'Use individual wallet settings instead of combined compatibility fields.', 'woocommerce-gateway-stripe' ),
						'type'              => 'boolean',
						'validate_callback' => 'rest_validate_request_arg',
					],
					'is_express_checkout_enabled'           => [
						'description'       => __( 'If Stripe express checkouts should be enabled.', 'woocommerce-gateway-stripe' ),
						'type'              => 'boolean',
						'validate_callback' => 'rest_validate_request_arg',
					],
					'express_checkout_button_type'          => [
						'description'       => __( 'Express checkout button types.', 'woocommerce-gateway-stripe' ),
						'type'              => 'string',
						'enum'              => array_keys( $form_fields['express_checkout_button_type']['options'] ),
						'validate_callback' => 'rest_validate_request_arg',
					],
					'express_checkout_button_theme'         => [
						'description'       => __( 'Express checkout button themes.', 'woocommerce-gateway-stripe' ),
						'type'              => 'string',
						'enum'              => array_keys( $form_fields['express_checkout_button_theme']['options'] ),
						'validate_callback' => 'rest_validate_request_arg',
					],
					'apple_pay_button_type'                 => [
						'description'       => __( 'Apple Pay button label.', 'woocommerce-gateway-stripe' ),
						'type'              => 'string',
						'enum'              => array_keys( $form_fields['express_checkout_button_type']['options'] ),
						'validate_callback' => 'rest_validate_request_arg',
					],
					'apple_pay_button_theme'                => [
						'description'       => __( 'Apple Pay button theme.', 'woocommerce-gateway-stripe' ),
						'type'              => 'string',
						'enum'              => array_keys( $form_fields['express_checkout_button_theme']['options'] ),
						'validate_callback' => 'rest_validate_request_arg',
					],
					'google_pay_button_type'                => [
						'description'       => __( 'Google Pay button label.', 'woocommerce-gateway-stripe' ),
						'type'              => 'string',
						'enum'              => array_keys( $form_fields['express_checkout_button_type']['options'] ),
						'validate_callback' => 'rest_validate_request_arg',
					],
					'google_pay_button_theme'               => [
						'description'       => __( 'Google Pay button theme.', 'woocommerce-gateway-stripe' ),
						'type'              => 'string',
						'enum'              => array_keys( $form_fields['express_checkout_button_theme']['options'] ),
						'validate_callback' => 'rest_validate_request_arg',
					],
					'express_checkout_button_size'          => [
						'description'       => __( 'Express checkout button sizes.', 'woocommerce-gateway-stripe' ),
						'type'              => 'string',
						// it can happen that `$form_fields['express_checkout_button_size']` is empty (in tests) - fixing temporarily.
						'enum'              => array_keys( isset( $form_fields['express_checkout_button_size']['options'] ) ? $form_fields['express_checkout_button_size']['options'] : [] ),
						'validate_callback' => 'rest_validate_request_arg',
					],
					// Deprecated aliases for `express_checkout_button_size`, kept so
					// pre-unification clients can still update the (now shared) size.
					'link_button_size'                      => [
						'description'       => __( 'Deprecated alias of express_checkout_button_size.', 'woocommerce-gateway-stripe' ),
						'type'              => 'string',
						'enum'              => array_keys( isset( $form_fields['express_checkout_button_size']['options'] ) ? $form_fields['express_checkout_button_size']['options'] : [] ),
						'validate_callback' => 'rest_validate_request_arg',
					],
					'amazon_pay_button_size'                => [
						'description'       => __( 'Deprecated alias of express_checkout_button_size.', 'woocommerce-gateway-stripe' ),
						'type'              => 'string',
						'enum'              => array_keys( isset( $form_fields['express_checkout_button_size']['options'] ) ? $form_fields['express_checkout_button_size']['options'] : [] ),
						'validate_callback' => 'rest_validate_request_arg',
					],
					'express_checkout_button_locations'     => [
						'description'       => __( 'Express checkout locations that should be enabled.', 'woocommerce-gateway-stripe' ),
						'type'              => 'array',
						'items'             => [
							'type' => 'string',
							'enum' => array_keys( $form_fields['express_checkout_button_locations']['options'] ),
						],
						'validate_callback' => 'rest_validate_request_arg',
					],
					'is_manual_capture_enabled'             => [
						'description'       => __( 'If manual capture of charges should be enabled.', 'woocommerce-gateway-stripe' ),
						'type'              => 'boolean',
						'validate_callback' => 'rest_validate_request_arg',
					],
					'is_saved_cards_enabled'                => [
						'description'       => __( 'If "Saved cards" should be enabled.', 'woocommerce-gateway-stripe' ),
						'type'              => 'boolean',
						'validate_callback' => 'rest_validate_request_arg',
					],
					'is_sepa_tokens_for_ideal'              => [
						'description'       => __( 'If "SEPA tokens for iDEAL | Wero" should be enabled.', 'woocommerce-gateway-stripe' ),
						'type'              => 'boolean',
						'validate_callback' => 'rest_validate_request_arg',
					],
					'is_sepa_tokens_for_bancontact_enabled' => [
						'description'       => __( 'If "SEPA tokens for Bancontact" should be enabled.', 'woocommerce-gateway-stripe' ),
						'type'              => 'boolean',
						'validate_callback' => 'rest_validate_request_arg',
					],
					'is_separate_card_form_enabled'         => [
						'description'       => __( 'If credit card number field, expiry date field, and CVC field should be separate.', 'woocommerce-gateway-stripe' ),
						'type'              => 'boolean',
						'validate_callback' => 'rest_validate_request_arg',
					],
					'is_short_statement_descriptor_enabled' => [
						'description'       => __( 'When enabled, we\'ll include the order number for card and express checkout transactions.', 'woocommerce-gateway-stripe' ),
						'type'              => 'boolean',
						'validate_callback' => 'rest_validate_request_arg',
					],
					'is_debug_log_enabled'                  => [
						'description'       => __( 'When enabled, payment error logs will be saved to WooCommerce > Status > Logs.', 'woocommerce-gateway-stripe' ),
						'type'              => 'boolean',
						'validate_callback' => 'rest_validate_request_arg',
					],
				],
			]
		);
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/payment_method_order',
			[
				'methods'             => WP_REST_Server::EDITABLE,
				'callback'            => [ $this, 'update_payment_methods_order' ],
				'permission_callback' => [ $this, 'check_permission' ],
				'args'                => [
					'ordered_payment_method_ids' => [
						'description'       => __( 'The order for the payment method IDs to be saved.', 'woocommerce-gateway-stripe' ),
						'type'              => 'array',
						'items'             => [
							'type' => 'string',
							'enum' => $this->gateway->get_upe_available_payment_methods(),
						],
						'validate_callback' => 'rest_validate_request_arg',
					],
				],
			]
		);
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/notice',
			[
				'methods'             => WP_REST_Server::EDITABLE,
				'callback'            => [ $this, 'dismiss_notice' ],
				'permission_callback' => [ $this, 'check_permission' ],
			]
		);
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/set_stripe_gateways_first',
			[
				'methods'             => WP_REST_Server::EDITABLE,
				'callback'            => [ $this, 'set_stripe_gateways_first' ],
				'permission_callback' => [ $this, 'check_permission' ],
			]
		);
	}

	/**
	 * Retrieve settings.
	 *
	 * @return WP_REST_Response
	 */
	public function get_settings() {
		// When UPE and the payment method configurations API are enabled, fetch the enabled payment methods from the payment method configurations API.
		// We force a refresh of the enabled payment methods (by passing true) when on the settings page to ensure the latest data.
		// The available payment methods are also fetched from the payment method configurations API under similar conditions,
		// but we do not force a refresh for available methods, since calling get_upe_enabled_payment_method_ids first already ensures the list is up to date.
		$enabled_payment_method_ids   = $this->gateway->get_upe_enabled_payment_method_ids( true );
		$available_payment_method_ids = $this->gateway->get_upe_available_payment_methods();
		$ordered_payment_method_ids   = WC_Stripe_Helper::get_upe_ordered_payment_method_ids( $this->gateway );

		// Derives the per-method button locations from the unified map, keeping the flat-array response contract.
		$express_checkout_helper = new WC_Stripe_Express_Checkout_Helper();
		$button_type             = $this->gateway->get_validated_option( 'express_checkout_button_type' );
		$button_theme            = $this->gateway->get_validated_option( 'express_checkout_button_theme' );

		return new WP_REST_Response(
			[
				/* Settings > General */
				'is_stripe_enabled'                     => $this->gateway->is_enabled(),
				'is_test_mode_enabled'                  => $this->gateway->is_in_test_mode(),

				/* Settings > Payments accepted on checkout */
				'enabled_payment_method_ids'            => array_values( array_intersect( $enabled_payment_method_ids, $available_payment_method_ids ) ), // only fetch enabled payment methods that are available.
				'available_payment_method_ids'          => $available_payment_method_ids,
				'ordered_payment_method_ids'            => array_values(
					array_diff(
						$ordered_payment_method_ids,
						[ WC_Stripe_Payment_Methods::AMAZON_PAY, WC_Stripe_Payment_Methods::LINK ]
					)
				), // exclude Amazon Pay and Link from this list as they are express methods only.
				/* Settings > Express checkouts */
				'amazon_pay_button_locations'           => $express_checkout_helper->get_button_locations( 'amazon_pay' ),
				'link_button_locations'                 => $express_checkout_helper->get_button_locations( 'link' ),
				'is_express_checkout_enabled'           => $this->gateway->is_express_checkout_enabled(),
				'is_apple_pay_enabled'                  => $this->gateway->is_apple_pay_enabled(),
				'is_google_pay_enabled'                 => $this->gateway->is_google_pay_enabled(),
				'apple_pay_button_locations'            => $express_checkout_helper->get_button_locations( 'apple_pay' ),
				'google_pay_button_locations'           => $express_checkout_helper->get_button_locations( 'google_pay' ),
				'express_checkout_button_type'          => $button_type,
				'express_checkout_button_theme'         => $button_theme,
				'apple_pay_button_type'                 => $express_checkout_helper->get_wallet_button_setting( 'apple_pay', 'type' ) ?? $button_type,
				'apple_pay_button_theme'                => $express_checkout_helper->get_wallet_button_setting( 'apple_pay', 'theme' ) ?? $button_theme,
				'google_pay_button_type'                => $express_checkout_helper->get_wallet_button_setting( 'google_pay', 'type' ) ?? $button_type,
				'google_pay_button_theme'               => $express_checkout_helper->get_wallet_button_setting( 'google_pay', 'theme' ) ?? $button_theme,
				'express_checkout_button_size'          => $this->gateway->get_validated_option( 'express_checkout_button_size' ),
				// Deprecated aliases: per-method sizes collapsed into the shared size.
				'link_button_size'                      => $this->gateway->get_validated_option( 'express_checkout_button_size' ),
				'amazon_pay_button_size'                => $this->gateway->get_validated_option( 'express_checkout_button_size' ),
				'express_checkout_button_locations'     => $express_checkout_helper->get_button_locations( 'apple_pay_google_pay' ),

				/* Settings > Payments & transactions */
				'is_manual_capture_enabled'             => ! $this->gateway->is_automatic_capture_enabled(),
				'is_saved_cards_enabled'                => 'yes' === $this->gateway->get_option( 'saved_cards' ),
				'is_sepa_tokens_for_ideal_enabled'      => 'yes' === $this->gateway->get_option( 'sepa_tokens_for_ideal' ),
				'is_sepa_tokens_for_bancontact_enabled' => 'yes' === $this->gateway->get_option( 'sepa_tokens_for_bancontact' ),
				'is_separate_card_form_enabled'         => 'no' === $this->gateway->get_option( 'inline_cc_form' ),
				'is_short_statement_descriptor_enabled' => 'yes' === $this->gateway->get_option( 'is_short_statement_descriptor_enabled' ),

				/* Settings > Advanced settings */
				'is_debug_log_enabled'                  => 'yes' === $this->gateway->get_option( 'logging' ),
				'is_upe_enabled'                        => true,
				'is_oc_enabled'                         => 'yes' === $this->gateway->get_option( 'optimized_checkout_element' ),
				'is_ap_enabled'                         => 'yes' === $this->gateway->get_option( 'adaptive_pricing' ),
				'oc_layout'                             => $this->gateway->get_validated_option( 'optimized_checkout_layout' ),
				'is_pmc_enabled'                        => WC_Stripe_Feature_Flags::is_pmc_sync_confirmation_enabled()
					? WC_Stripe_Payment_Method_Configurations::is_enabled()
					: 'yes' === $this->gateway->get_option( 'pmc_enabled' ),
			]
		);
	}

	/**
	 * Update settings.
	 *
	 * @param WP_REST_Request $request Full data about the request.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_settings( WP_REST_Request $request ) {
		return WC_Stripe_Payment_Method_Configurations::with_sync_settings_lock(
			function () use ( $request ) {
				return $this->save_settings( $request );
			}
		);
	}

	/**
	 * The enclosing lock keeps ordinary saves from overwriting a review resolution.
	 *
	 * @since x.x.x
	 * @param WP_REST_Request $request Full data about the request.
	 * @return WP_REST_Response
	 */
	private function save_settings( WP_REST_Request $request ) {
		// Each update_* call below persists the whole option, so start from what is in the
		// database rather than the copy this instance loaded before any earlier write.
		$this->gateway->init_settings();
		/* Settings > General */
		$this->update_is_stripe_enabled( $request );

		/* Settings > Payments accepted on checkout + Express checkouts */
		$payment_method_ids_to_enable  = $this->get_payment_method_ids_to_enable( $request );
		$is_upe_enabled                = $request->get_param( 'is_upe_enabled' );
		$update_payment_methods_result = $this->update_enabled_payment_methods( $payment_method_ids_to_enable, $is_upe_enabled );
		if ( ! WC_Stripe_Payment_Method_Configurations::is_enabled() ) {
			// We need to update a separate setting for legacy checkout.
			if ( $this->uses_wallet_fields( $request, 'is_express_checkout_enabled' ) ) {
				$this->update_wallet_enabled_settings( $request );
			} else {
				$this->update_is_express_checkout_enabled_for_legacy_checkout( $request );
			}
		}
		// Ensure we update the test mode flag after the payment methods are updated.
		// The current UI shows payment methods and test mode in different UI pages,
		// but the client code bundles all updates in a single API call.
		// This code therefore ensures that we apply mode-specific payment method updates before we switch the mode,
		// as the client code presumably loaded the payment method details using the current, pre-change mode.
		$this->update_is_test_mode_enabled( $request );

		$this->update_express_checkout_settings( $request );
		$this->update_express_checkout_button_locations( $request );

		/* Settings > Payments & transactions */
		$this->update_is_manual_capture_enabled( $request );
		$this->update_is_saved_cards_enabled( $request );
		$this->update_is_sepa_tokens_for_ideal_enabled( $request );
		$this->update_is_sepa_tokens_for_bancontact_enabled( $request );
		$this->update_is_separate_card_form_enabled( $request );
		$this->update_is_short_account_statement_enabled( $request );

		/* Settings > Advanced settings */
		$this->update_is_debug_log_enabled( $request );
		$this->update_oc_settings( $request );

		// Handle a PMC update error last so updates to other settings are saved.
		// Return an HTTP 502 error code because the error comes from Stripe.
		if ( is_wp_error( $update_payment_methods_result ) ) {
			return new WP_REST_Response( [ 'message' => $update_payment_methods_result->get_error_message() ], 502 );
		}

		return new WP_REST_Response( [], 200 );
	}

	/**
	 * Returns the payment method IDs to enable.
	 *
	 * @param WP_REST_Request $request Request object.
	 *
	 * @return string[]|null
	 */
	private function get_payment_method_ids_to_enable( WP_REST_Request $request ) {
		$payment_method_ids_to_enable = $request->get_param( 'enabled_payment_method_ids' );

		if ( ! is_array( $payment_method_ids_to_enable ) ) {
			return null;
		}

		$is_upe_enabled = $request->get_param( 'is_upe_enabled' );

		// Card is required for both wallets, even when a partial request carries their current selection.
		if ( $is_upe_enabled && in_array( WC_Stripe_Payment_Methods::CARD, $payment_method_ids_to_enable, true ) ) {
			foreach ( $this->get_wallet_enable_targets( $request ) as $wallet => $enabled ) {
				if ( $enabled ) {
					$payment_method_ids_to_enable[] = $wallet;
				}
			}
		}

		// Amazon Pay cannot be enabled when taxes are based on the customer billing address.
		if ( ! empty( $payment_method_ids_to_enable ) && in_array( WC_Stripe_Payment_Methods::AMAZON_PAY, $payment_method_ids_to_enable, true ) &&
			'billing' === get_option( 'woocommerce_tax_based_on' )
		) {
			$payment_method_ids_to_enable = array_diff(
				$payment_method_ids_to_enable,
				[ WC_Stripe_Payment_Methods::AMAZON_PAY ]
			);
		}

		return $payment_method_ids_to_enable;
	}

	private function uses_wallet_fields( WP_REST_Request $request, string $legacy_field ): bool {
		// Older clients echo every GET field, so presence of a wallet value is not proof of an edit.
		return true === $request->get_param( 'uses_wallet_fields' ) || null === $request->get_param( $legacy_field );
	}

	private function get_wallet_enable_targets( WP_REST_Request $request ): array {
		$current = [
			'apple_pay'  => $this->gateway->is_apple_pay_enabled(),
			'google_pay' => $this->gateway->is_google_pay_enabled(),
		];
		if ( ! $this->uses_wallet_fields( $request, 'is_express_checkout_enabled' ) ) {
			if ( ! $request->get_param( 'is_express_checkout_enabled' ) ) {
				return [
					'apple_pay'  => false,
					'google_pay' => false,
				];
			}
			return array_filter( $current ) ? $current : [
				'apple_pay'  => true,
				'google_pay' => true,
			];
		}
		foreach ( $current as $wallet => $enabled ) {
			$current[ $wallet ] = $request->get_param( 'is_' . $wallet . '_enabled' ) ?? $enabled;
		}
		return $current;
	}

	private function update_wallet_enabled_settings( WP_REST_Request $request ): void {
		if ( null === $request->get_param( 'is_apple_pay_enabled' ) && null === $request->get_param( 'is_google_pay_enabled' ) ) {
			return;
		}
		$current = [
			'apple_pay'  => $this->gateway->is_apple_pay_enabled(),
			'google_pay' => $this->gateway->is_google_pay_enabled(),
		];
		$targets = $this->get_wallet_enable_targets( $request );
		if ( $targets === $current ) {
			return;
		}
		$settings = WC_Stripe::get_instance()->get_settings();
		$is_split = in_array( $settings['apple_pay_enabled'] ?? null, [ 'yes', 'no' ], true ) && in_array( $settings['google_pay_enabled'] ?? null, [ 'yes', 'no' ], true );
		if ( $is_split || $targets['apple_pay'] !== $targets['google_pay'] ) {
			foreach ( $targets as $wallet => $enabled ) {
				$settings[ $wallet . '_enabled' ] = $enabled ? 'yes' : 'no';
			}
		}
		$settings['express_checkout'] = array_filter( $targets ) ? 'yes' : 'no';
		WC_Stripe::get_instance()->update_settings( $settings );
		$this->gateway->init_settings();
	}

	/**
	 * Updates the order of available payment methods in settings.
	 *
	 * @param WP_REST_Request $request Request object.
	 *
	 * @return WP_REST_Response
	 */
	public function update_payment_methods_order( WP_REST_Request $request ) {
		$ordered_payment_method_ids = $request->get_param( 'ordered_payment_method_ids' );

		if ( empty( $ordered_payment_method_ids ) ) {
			return new WP_REST_Response( [], 403 );
		}

		$this->gateway->update_option( 'stripe_upe_payment_method_order', $ordered_payment_method_ids );

		WC_Stripe_Helper::add_stripe_methods_in_woocommerce_gateway_order( $ordered_payment_method_ids );

		return new WP_REST_Response( [], 200 );
	}

	/**
	 * Updates Stripe enabled status.
	 *
	 * @param WP_REST_Request $request Request object.
	 *
	 * @return void
	 */
	private function update_is_stripe_enabled( WP_REST_Request $request ) {
		$is_stripe_enabled = $request->get_param( 'is_stripe_enabled' );

		if ( null === $is_stripe_enabled ) {
			return;
		}

		if ( $is_stripe_enabled ) {
			$this->gateway->enable();
		} else {
			$this->gateway->disable();
		}
	}

	/**
	 * Updates Stripe test mode.
	 *
	 * @param WP_REST_Request $request Request object.
	 *
	 * @return void
	 */
	private function update_is_test_mode_enabled( WP_REST_Request $request ): void {
		$is_test_mode_enabled = $request->get_param( 'is_test_mode_enabled' );

		if ( null === $is_test_mode_enabled ) {
			return;
		}

		// Prevent switching to live mode when no live account is connected.
		if ( ! $is_test_mode_enabled && ! WC_Stripe_Helper::is_connected( 'live' ) ) {
			return;
		}

		// Prevent switching to test mode when no test account is connected.
		if ( $is_test_mode_enabled && ! WC_Stripe_Helper::is_connected( 'test' ) ) {
			return;
		}

		// If the new value matches the existing mode, we don't need to update.
		if ( WC_Stripe_Mode::is_test() === (bool) $is_test_mode_enabled ) {
			return;
		}

		$this->gateway->update_option( 'testmode', $is_test_mode_enabled ? 'yes' : 'no' );

		// Ensure we clear the PMC in-memory cache after switching the mode.
		WC_Stripe_Payment_Method_Configurations::clear_in_memory_payment_method_configuration_cache();
	}

	/**
	 * Updates the "payment request" enable/disable settings.
	 *
	 * @param WP_REST_Request $request Request object.
	 *
	 * @return void
	 */
	private function update_is_express_checkout_enabled_for_legacy_checkout( WP_REST_Request $request ) {
		$is_express_checkout_enabled = $request->get_param( 'is_express_checkout_enabled' );

		if ( null === $is_express_checkout_enabled ) {
			return;
		}

		$this->gateway->update_option( 'express_checkout', $is_express_checkout_enabled ? 'yes' : 'no' );
	}

	/**
	 * Updates manual capture.
	 *
	 * @param WP_REST_Request $request Request object.
	 *
	 * @return void
	 */
	private function update_is_manual_capture_enabled( WP_REST_Request $request ) {
		$is_manual_capture_enabled = $request->get_param( 'is_manual_capture_enabled' );

		if ( null === $is_manual_capture_enabled ) {
			return;
		}

		$this->gateway->update_option( 'capture', $is_manual_capture_enabled ? 'no' : 'yes' );
	}

	/**
	 * Updates "saved cards" feature.
	 *
	 * @param WP_REST_Request $request Request object.
	 *
	 * @return void
	 */
	private function update_is_saved_cards_enabled( WP_REST_Request $request ) {
		$is_saved_cards_enabled = $request->get_param( 'is_saved_cards_enabled' );

		if ( null === $is_saved_cards_enabled ) {
			return;
		}

		$this->gateway->update_option( 'saved_cards', $is_saved_cards_enabled ? 'yes' : 'no' );
	}

	/**
	 * Updates "SEPA tokens for other iDEAL" feature.
	 *
	 * @param WP_REST_Request $request Request object.
	 *
	 * @return void
	 */
	private function update_is_sepa_tokens_for_ideal_enabled( WP_REST_Request $request ) {
		$is_sepa_tokens_for_ideal_enabled = $request->get_param( 'is_sepa_tokens_for_ideal_enabled' );

		if ( null === $is_sepa_tokens_for_ideal_enabled ) {
			return;
		}

		$this->gateway->update_option( 'sepa_tokens_for_ideal', $is_sepa_tokens_for_ideal_enabled ? 'yes' : 'no' );
	}

	/**
	 * Updates "SEPA tokens for Bancontact" feature.
	 *
	 * @param WP_REST_Request $request Request object.
	 *
	 * @return void
	 */
	private function update_is_sepa_tokens_for_bancontact_enabled( WP_REST_Request $request ) {
		$is_sepa_tokens_for_bancontact_enabled = $request->get_param( 'is_sepa_tokens_for_bancontact_enabled' );

		if ( null === $is_sepa_tokens_for_bancontact_enabled ) {
			return;
		}

		$this->gateway->update_option( 'sepa_tokens_for_bancontact', $is_sepa_tokens_for_bancontact_enabled ? 'yes' : 'no' );
	}

	/**
	 * Updates "separate card form" feature.
	 *
	 * @param WP_REST_Request $request Request object.
	 *
	 * @return void
	 */
	private function update_is_separate_card_form_enabled( WP_REST_Request $request ) {
		$is_separate_card_form_enabled = $request->get_param( 'is_separate_card_form_enabled' );

		if ( null === $is_separate_card_form_enabled ) {
			return;
		}

		$this->gateway->update_option( 'inline_cc_form', $is_separate_card_form_enabled ? 'no' : 'yes' );
	}

	/**
	 * Updates whether short account statement should be used.
	 *
	 * @param WP_REST_Request $request Request object.
	 *
	 * @return void
	 */
	private function update_is_short_account_statement_enabled( WP_REST_Request $request ) {
		$is_short_account_statement_enabled = $request->get_param( 'is_short_statement_descriptor_enabled' );

		if ( null === $is_short_account_statement_enabled ) {
			return;
		}

		$this->gateway->update_option( 'is_short_statement_descriptor_enabled', $is_short_account_statement_enabled ? 'yes' : 'no' );
	}

	/**
	 * Updates whether debug logging is enabled.
	 *
	 * @param WP_REST_Request $request Request object.
	 *
	 * @return void
	 */
	private function update_is_debug_log_enabled( WP_REST_Request $request ) {
		$is_debug_log_enabled = $request->get_param( 'is_debug_log_enabled' );

		if ( null === $is_debug_log_enabled ) {
			return;
		}

		$this->gateway->update_option( 'logging', $is_debug_log_enabled ? 'yes' : 'no' );
	}

	/**
	 * Saves the express checkout button locations.
	 *
	 * The UI edits one map, but each method keeps its own option so a rollback to a
	 * version that reads the per-method options still sees the merchant's choices.
	 *
	 * @param WP_REST_Request $request Full data about the request.
	 * @return void
	 */
	private function update_express_checkout_button_locations( WP_REST_Request $request ): void {
		$uses_wallet_fields = $this->uses_wallet_fields( $request, 'express_checkout_button_locations' );
		if ( $uses_wallet_fields ) {
			$this->update_wallet_locations( $request );
		}
		foreach ( WC_Stripe_Express_Checkout_Helper::get_button_location_option_keys() as $option_key ) {
			if ( $uses_wallet_fields && 'express_checkout_button_locations' === $option_key ) {
				continue;
			}
			$value = $request->get_param( $option_key );
			if ( null === $value ) {
				continue;
			}
			$this->gateway->update_validated_option( $option_key, array_values( (array) $value ) );
		}
	}

	private function update_wallet_locations( WP_REST_Request $request ): void {
		if ( null === $request->get_param( 'apple_pay_button_locations' ) && null === $request->get_param( 'google_pay_button_locations' ) ) {
			return;
		}
		$helper  = new WC_Stripe_Express_Checkout_Helper();
		$targets = [];
		$changed = false;
		foreach ( [ 'apple_pay', 'google_pay' ] as $wallet ) {
			$current                                  = $helper->get_button_locations( $wallet );
			$target                                   = $request->get_param( $wallet . '_button_locations' ) ?? $current;
			$target                                   = array_values( array_unique( $target ) );
			$targets[ $wallet . '_button_locations' ] = $target;
			$changed                                  = $changed || array_diff( $target, $current ) || array_diff( $current, $target );
		}
		if ( ! $changed ) {
			return;
		}
		$targets['express_checkout_button_locations'] = array_values( array_unique( array_merge( $targets['apple_pay_button_locations'], $targets['google_pay_button_locations'] ) ) );
		WC_Stripe::get_instance()->update_settings( array_merge( WC_Stripe::get_instance()->get_settings(), $targets ) );
		$this->gateway->init_settings();
	}

	/**
	 * Updates appearance attributes of the payment request button.
	 *
	 * @param WP_REST_Request $request Request object.
	 *
	 * @return void
	 */
	private function update_express_checkout_settings( WP_REST_Request $request ) {
		$helper = new WC_Stripe_Express_Checkout_Helper();

		foreach ( [ 'type', 'theme' ] as $attribute ) {
			$settings           = WC_Stripe::get_instance()->get_settings();
			$legacy_key         = 'express_checkout_button_' . $attribute;
			$legacy_value       = $this->gateway->get_validated_option( $legacy_key );
			$uses_wallet_fields = $this->uses_wallet_fields( $request, $legacy_key );
			if ( $uses_wallet_fields ) {
				foreach ( [ 'apple_pay', 'google_pay' ] as $wallet ) {
					$key     = $wallet . '_button_' . $attribute;
					$value   = $request->get_param( $key );
					$current = $helper->get_wallet_button_setting( $wallet, $attribute ) ?? $legacy_value;
					// Full-object saves echo inherited values; only an actual edit should create an override.
					if ( null !== $value && $value !== $current ) {
						$settings[ $key ] = $value;
					}
				}
			} elseif ( $request->get_param( $legacy_key ) !== $legacy_value ) {
				// An older client deliberately changing the shared value must still change both wallets.
				unset( $settings[ 'apple_pay_button_' . $attribute ], $settings[ 'google_pay_button_' . $attribute ] );
			}

			if ( WC_Stripe::get_instance()->get_settings() !== $settings ) {
				WC_Stripe::get_instance()->update_settings( $settings );
				$this->gateway->init_settings();
			}
			if ( ! $uses_wallet_fields ) {
				$this->gateway->update_validated_option( $legacy_key, $request->get_param( $legacy_key ) );
			}
		}

		// Deprecated aliases: pre-unification clients may still send a per-method
		// size. They update the shared size, but the shared parameter wins.
		$size = $request->get_param( 'express_checkout_button_size' )
			?? $request->get_param( 'link_button_size' )
			?? $request->get_param( 'amazon_pay_button_size' );
		if ( null === $size ) {
			return;
		}

		// The per-method size options are no longer read, but they are kept in step with
		// the shared size so a rollback to a version that reads them shows the same size.
		foreach ( [ 'express_checkout_button_size', 'link_button_size', 'amazon_pay_button_size' ] as $option_key ) {
			$this->gateway->update_validated_option( $option_key, $size );
		}
	}

	/**
	 * Updates the "Optimized Checkout" settings.
	 *
	 * @param WP_REST_Request $request Request object.
	 *
	 * @return void
	 */
	private function update_oc_settings( WP_REST_Request $request ) {
		$attributes            = [
			'is_oc_enabled' => 'optimized_checkout_element',
			'is_ap_enabled' => 'adaptive_pricing',
			'oc_layout'     => 'optimized_checkout_layout',
		];
		$tracks_event_prefixes = [
			'is_oc_enabled' => 'wcstripe_oc',
			'is_ap_enabled' => 'wcstripe_ap',
		];
		foreach ( $attributes as $request_key => $attribute ) {
			$value = $request->get_param( $request_key );

			if ( null === $value ) {
				continue;
			}

			// Special handling for boolean settings except for oc_layout.
			if ( 'oc_layout' !== $request_key ) {
				$value = $value ? 'yes' : 'no';
			}
			$current_value = $this->gateway->get_option( $attribute );

			$this->gateway->update_validated_option( $attribute, $value );
			// Saving OC/AP can synchronously replace webhook credentials; reload them before the next gateway save.
			$this->gateway->init_settings();

			if ( isset( $tracks_event_prefixes[ $request_key ] ) && $value !== $current_value && function_exists( 'wc_admin_record_tracks_event' ) ) {
				wc_admin_record_tracks_event(
					$tracks_event_prefixes[ $request_key ] . ( 'yes' === $value ? '_enabled' : '_disabled' ),
					WC_Stripe_Tracks::add_default_event_properties( [ 'source' => 'settings_rest_api' ] )
				);
			}
		}
	}

	/**
	 * Updates the list of enabled payment methods.
	 *
	 * @param array|null $payment_method_ids_to_enable The list of payment method ids to enable, or null to skip.
	 * @param bool|null  $is_upe_enabled               Whether UPE is enabled.
	 *
	 * @return true|\WP_Error|null True on success, WP_Error on failure, null if skipped.
	 */
	private function update_enabled_payment_methods( $payment_method_ids_to_enable, $is_upe_enabled ) {
		if ( null === $is_upe_enabled ) {
			return null;
		}

		if ( null === $payment_method_ids_to_enable ) {
			return null;
		}

		return $this->gateway->update_enabled_payment_methods( $payment_method_ids_to_enable );
	}

	/**
	 * Set `wc_stripe_show_customization_notice` as `no` to dismiss notice.
	 *
	 * @param WP_REST_Request $request Request object.
	 *
	 * @return WP_REST_Response
	 *
	 * @deprecated since 9.6.0, use `dismiss_notice` instead.
	 */
	public function dismiss_customization_notice( WP_REST_Request $request ) {
		wc_deprecated_function( __METHOD__, '9.6.0', 'WC_REST_Stripe_Settings_Controller::dismiss_notice()' );

		return $this->dismiss_notice( $request );
	}

	/**
	 * Dismisses settings notices such as the customization notice and BNPL promotion banner.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response
	 */
	public function dismiss_notice( WP_REST_Request $request ) {
		// Map of supported request parameters to the corresponding option names.
		// For now, parameters map directly to option names, but we should decouple them in the future.
		$notice_parameters = [
			'wc_stripe_show_ap_only_banner'             => 'wc_stripe_show_ap_only_banner',
			'wc_stripe_show_bnpl_promotion_banner'      => 'wc_stripe_show_bnpl_promotion_banner',
			'wc_stripe_show_customization_notice'       => 'wc_stripe_show_customization_notice',
			'wc_stripe_show_oc_promotion_banner'        => 'wc_stripe_show_oc_promotion_banner',
			'wc_stripe_show_ocs_ap_banner'              => 'wc_stripe_show_ocs_ap_banner',
			'wc_stripe_show_ocs_only_banner'            => 'wc_stripe_show_ocs_only_banner',
			'wc_stripe_show_optimized_checkout_notice'  => 'wc_stripe_show_optimized_checkout_notice',
			'wc_stripe_show_stripe_first_method_notice' => 'wc_stripe_show_stripe_first_method_notice',
			'wc_stripe_show_stripe_tax_banner'          => 'wc_stripe_show_stripe_tax_banner',
		];

		// Loop through the supported request parameters once and perform any requested updates.
		$has_any_parameter = false;
		foreach ( $notice_parameters as $parameter_name => $option_name ) {
			if ( $request->has_param( $parameter_name ) ) {
				$has_any_parameter = true;

				update_option( $option_name, 'no' );
			}
		}

		$response = [];
		if ( $has_any_parameter ) {
			$response['result'] = 'notice dismissed';
		}

		return new WP_REST_Response( $response, 200 );
	}

	/**
	 * Moves Stripe gateways to the first positions in WooCommerce gateway order.
	 *
	 * @return WP_REST_Response
	 */
	public function set_stripe_gateways_first() {
		WC_Stripe_Helper::move_stripe_gateways_to_top_in_woocommerce_gateway_order();

		return new WP_REST_Response( [ 'result' => 'Stripe moved to first position' ], 200 );
	}
}
