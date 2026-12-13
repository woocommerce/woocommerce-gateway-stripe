<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'WC_Stripe_Connect' ) ) {
	/**
	 * Stripe Connect class.
	 */
	class WC_Stripe_Connect {

		/**
		 * Stripe connect api.
		 *
		 * @var WC_Stripe_Connect_API $api
		 */
		private $api;

		/**
		 * Scope settings listeners to the site whose credentials are being rotated.
		 *
		 * @since x.x.x
		 * @var int|null
		 */
		private static $refreshing_blog_id = null;

		/**
		 * Identifies credential rotation even when refresh_connection() is called outside Action Scheduler.
		 *
		 * @since x.x.x
		 * @internal
		 * @return bool
		 */
		public static function is_refreshing_connection(): bool {
			return get_current_blog_id() === self::$refreshing_blog_id;
		}

		/**
		 * Constructor.
		 *
		 * @param WC_Stripe_Connect_API $api stripe connect api.
		 */
		public function __construct( WC_Stripe_Connect_API $api ) {
			$this->api = $api;
		}

		/**
		 * Registers the connection hooks. Kept out of the constructor so
		 * instantiating the class never stacks duplicate callbacks; the
		 * bootstrap calls this exactly once.
		 *
		 * @since 11.0.0
		 * @return void
		 */
		public function register_hooks(): void {
			// refresh the connection, triggered by Action Scheduler
			add_action( 'wc_stripe_refresh_connection', [ $this, 'refresh_connection' ] );

			add_action( 'admin_init', [ $this, 'maybe_handle_redirect' ] );
		}

		/**
		 * Gets the OAuth URL for Stripe onboarding flow
		 *
		 * @param string $return_url The URL to return to after OAuth flow.
		 * @param string $mode       Optional. The mode to connect to. 'live' or 'test'. Default is 'live'.
		 *
		 * @return string|WP_Error
		 */
		public function get_oauth_url( $return_url = '', $mode = 'live' ) {

			if ( empty( $return_url ) ) {
				$return_url = admin_url( 'admin.php?page=wc-settings&tab=checkout&section=stripe&panel=settings' );
			}

			if ( 'test' !== $mode && substr( $return_url, 0, 8 ) !== 'https://' ) {
				return new WP_Error( 'invalid_url_protocol', __( 'Your site must be served over HTTPS in order to connect your Stripe account automatically.', 'woocommerce-gateway-stripe' ) );
			}

			$return_url = add_query_arg( '_wpnonce', wp_create_nonce( 'wcs_stripe_connected' ), $return_url );

			$result = $this->api->get_stripe_oauth_init( $return_url, $mode );

			if ( is_wp_error( $result ) ) {
				return $result;
			}

			WC_Stripe_Database_Cache::set_with_mode( 'oauth_connect_state', $result->state, 6 * HOUR_IN_SECONDS, $mode );

			if ( WC_Stripe_Helper::is_verbose_debug_mode_enabled() ) {
				WC_Stripe_Logger::debug(
					"OAuth: Generated {$mode} connect URL",
					[
						'current_stripe_api_key' => WC_Stripe_API::get_masked_secret_key(),
						'connect_mode'           => $mode,
						'connect_type'           => $result->type,
						'wcc_response'           => self::redact_sensitive_data( $result ),
					]
				);
			}

			return $result->oauthUrl; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		}

		/**
		 * Initiate OAuth connection request to Connect Server
		 *
		 * @param string $state State token to prevent request forgery.
		 * @param string $code  OAuth code.
		 * @param string $type  Optional. The type of the connection. 'connect' or 'app'. Default is 'connect'.
		 * @param string $mode  Optional. The mode to connect to. 'live' or 'test'. Default is 'live'.
		 *
		 * @return stdClass|WP_Error
		 */
		public function connect_oauth( $state, $code, $type = 'connect', $mode = 'live' ) {
			// Claim the settings write before consuming the one-use OAuth state or exchanging tokens.
			return WC_Stripe_Payment_Method_Configurations::with_sync_settings_lock(
				function () use ( $state, $code, $type, $mode ) {
					return $this->exchange_oauth_credentials( $state, $code, $type, $mode );
				}
			);
		}

		/**
		 * The enclosing lock is acquired before the one-use OAuth state is consumed.
		 *
		 * @since x.x.x
		 * @param string $state State token.
		 * @param string $code OAuth code.
		 * @param string $type Connection type.
		 * @param string $mode Connection mode.
		 * @return stdClass|WP_Error
		 */
		private function exchange_oauth_credentials( $state, $code, $type, $mode ) {
			// The state parameter is used to protect against CSRF.
			// It's a unique, randomly generated, opaque, and non-guessable string that is sent when starting the
			// authentication request and validated when processing the response.
			$stored_state = WC_Stripe_Database_Cache::get_with_mode( 'oauth_connect_state', $mode );
			if ( $stored_state !== $state ) {
				if ( WC_Stripe_Helper::is_verbose_debug_mode_enabled() ) {
					WC_Stripe_Logger::error(
						'OAuth: Invalid state received from the WCC server',
						[
							'current_stripe_api_key' => WC_Stripe_API::get_masked_secret_key(),
							'connect_mode'           => $mode,
							'connect_type'           => $type,
							'state'                  => self::redact_string( $state ),
							'code'                   => self::redact_string( $code ),
							'stored_state'           => false === $stored_state ? 'false' : self::redact_string( $stored_state ),
						]
					);
				}
				return new WP_Error( 'Invalid state received from the WCC server' );
			}
			// Delete the state from the cache immediately after validating it to prevent duplicate requests.
			WC_Stripe_Database_Cache::delete_with_mode( 'oauth_connect_state', $mode );

			$response = $this->api->get_stripe_oauth_keys( $code, $type, $mode );

			if ( is_wp_error( $response ) ) {
				if ( WC_Stripe_Helper::is_verbose_debug_mode_enabled() ) {
					WC_Stripe_Logger::error(
						'OAuth: Unable to exchange OAuth code for account keys',
						[
							'current_stripe_api_key' => WC_Stripe_API::get_masked_secret_key(),
							'connect_mode'           => $mode,
							'connect_type'           => $type,
							'state'                  => self::redact_string( $state ),
							'code'                   => self::redact_string( $code ),
							'response'               => self::redact_sensitive_data( $response ),
						]
					);
				}

				return $response;
			}

			$response = $this->save_stripe_keys( $response, $type, $mode );
			// Token refresh also saves keys, so only an explicit reconnection dismisses this warning.
			if ( ! is_wp_error( $response ) ) {
				delete_option( 'wc_stripe_oauth_deauthorization_failed_modes' );
			}

			return $response;
		}

		/**
		 * Handle redirect back from oauth-init or credentials reset
		 */
		public function maybe_handle_redirect() {
			if ( ! is_admin() ) {
				return;
			}

			if ( ! current_user_can( 'manage_woocommerce' ) ) {
				return;
			}

			// redirect from oauth-init
			if ( isset( $_GET['wcs_stripe_code'], $_GET['wcs_stripe_state'] ) ) {
				$nonce = isset( $_GET['_wpnonce'] ) ? wc_clean( wp_unslash( $_GET['_wpnonce'] ) ) : '';
				$state = wc_clean( wp_unslash( $_GET['wcs_stripe_state'] ) );
				$code  = wc_clean( wp_unslash( $_GET['wcs_stripe_code'] ) );
				$type  = isset( $_GET['wcs_stripe_type'] ) ? wc_clean( wp_unslash( $_GET['wcs_stripe_type'] ) ) : 'connect';
				$mode  = isset( $_GET['wcs_stripe_mode'] ) ? wc_clean( wp_unslash( $_GET['wcs_stripe_mode'] ) ) : 'live';

				$is_verbose_debug_mode_enabled = WC_Stripe_Helper::is_verbose_debug_mode_enabled();
				if ( $is_verbose_debug_mode_enabled ) {
					WC_Stripe_Logger::debug(
						'OAuth: Processing redirect back from Stripe/WCC',
						[
							'current_stripe_api_key' => WC_Stripe_API::get_masked_secret_key(),
							'connect_mode'           => $mode,
							'connect_type'           => $type,
							'state'                  => self::redact_string( $state ),
							'code'                   => self::redact_string( $code ),
							'nonce'                  => self::redact_string( $nonce ),
						]
					);
				}

				if ( ! wp_verify_nonce( $nonce, 'wcs_stripe_connected' ) ) {
					WC_Stripe_Logger::error(
						'OAuth: Invalid nonce received from the WCC server',
						[
							'current_stripe_api_key' => WC_Stripe_API::get_masked_secret_key(),
							'connect_mode'           => $mode,
							'connect_type'           => $type,
							'nonce'                  => self::redact_string( $nonce ),
						]
					);

					$redirect_url = remove_query_arg( [ 'wcs_stripe_state', 'wcs_stripe_code', 'wcs_stripe_type', 'wcs_stripe_mode' ] );
					$redirect_url = add_query_arg( [ 'wc_stripe_connect_error' => 'expired_nonce' ], $redirect_url );

					wp_safe_redirect( esc_url_raw( $redirect_url ) );
					exit;
				}

				$response = $this->connect_oauth( $state, $code, $type, $mode );

				$connection_type = is_string( $type ) ? $type : '';
				$key_mode        = is_string( $mode ) ? $mode : '';
				$this->record_account_connect_tracks_event( is_wp_error( $response ) ? $response->get_error_code() : null, $connection_type, $key_mode );

				$redirect_url = remove_query_arg( [ 'wcs_stripe_state', 'wcs_stripe_code', 'wcs_stripe_type', 'wcs_stripe_mode' ] );
				if ( ! is_wp_error( $response ) ) {
					$redirect_url = add_query_arg( [ 'wc_stripe_connected' => 'true' ], $redirect_url );
				}

				if ( $is_verbose_debug_mode_enabled ) {
					$log_data = [
						'current_stripe_api_key' => WC_Stripe_API::get_masked_secret_key(),
						'connect_mode'           => $mode,
						'connect_type'           => $type,
						'state'                  => self::redact_string( $state ),
						'code'                   => self::redact_string( $code ),
						'nonce'                  => self::redact_string( $nonce ),
						'connect_response'       => self::redact_sensitive_data( $response ),
						'redirect_url'           => self::redact_sensitive_data( $redirect_url ),
					];

					if ( ! is_wp_error( $response ) ) {
						WC_Stripe_Logger::debug( 'OAuth: Account connected successfully', $log_data );
					} else {
						WC_Stripe_Logger::error( 'OAuth: Account connection failed', $log_data );
					}
				}

				wp_safe_redirect( esc_url_raw( $redirect_url ) );
				exit;
			}
		}

		/**
		 * Helper function to clear some important caches after a key update.
		 */
		public function clear_caches_after_key_update(): void {
			// Note that we also need to update the fallback PMC details, but we can't simply wipe that data.

			// Clear PMC cache after key updates.
			WC_Stripe_Payment_Method_Configurations::clear_payment_method_configuration_cache();

			// Clear the account cache; the new keys may belong to a different account.
			WC_Stripe::get_instance()->account->clear_cache();
		}

		/**
		 * Saves Stripe keys after OAuth response
		 *
		 * @param stdClass $result OAuth's response result.
		 * @param string   $type   Optional. The type of the connection. 'connect' or 'app'. Default is 'connect'.
		 * @param string   $mode   Optional. The mode to connect to. 'live' or 'test'. Default is 'live'.
		 *
		 * @return stdClass|WP_Error OAuth's response result or WP_Error.
		 */
		private function save_stripe_keys( $result, $type = 'connect', $mode = 'live' ) {
			$is_verbose_debug_mode_enabled = WC_Stripe_Helper::is_verbose_debug_mode_enabled();

			if ( $is_verbose_debug_mode_enabled ) {
				WC_Stripe_Logger::debug(
					'OAuth: Saving account keys',
					[
						'current_stripe_api_key' => WC_Stripe_API::get_masked_secret_key(),
						'connect_mode'           => $mode,
						'connect_type'           => $type,
						'result'                 => self::redact_sensitive_data( $result ),
					]
				);
			}

			if ( ! isset( $result->publishableKey, $result->secretKey ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
				return new WP_Error( 'invalid_credentials', 'Invalid credentials received from WooCommerce Connect server' );
			}

			if ( 'app' === $type && ! isset( $result->refreshToken ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
				return new WP_Error( 'invalid_credentials', 'Invalid credentials received from WooCommerce Connect server' );
			}

			$publishable_key = $result->publishableKey; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			$secret_key      = $result->secretKey; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			$is_test         = 'live' !== $mode;
			$prefix          = $is_test ? 'test_' : '';
			$current_options = WC_Stripe_Helper::get_stripe_settings();

			// Installation saves settings before OAuth; stored keys in either mode, even expired ones, identify a reconnect.
			$is_first_connection                        = ! $this->is_connected( 'live' ) && ! $this->is_connected( 'test' );
			$options                                    = $is_first_connection ? array_merge( $this->get_default_stripe_config(), $current_options ) : $current_options;
			$options['enabled']                         = 'yes';
			$options['testmode']                        = $is_test ? 'yes' : 'no';
			$options['upe_checkout_experience_enabled'] = $this->get_upe_checkout_experience_enabled();
			$options[ $prefix . 'publishable_key' ]     = $publishable_key;
			$options[ $prefix . 'secret_key' ]          = $secret_key;
			$options[ $prefix . 'connection_type' ]     = $type;
			if ( WC_Stripe_Feature_Flags::is_pmc_sync_confirmation_enabled() ) {
				// A first connection writes no flag at all: $options already carries any stored
				// value, a brand-new settings row gets 'yes' from the creation seed in
				// gateway_settings_update(), and a retained row without the flag stays
				// unconfirmed. An explicit fallback here would override the seed.
				if ( ! $is_first_connection ) {
					// Renewing the same account's credentials — including scheduled App OAuth
					// token refreshes — keeps the confirmed state regardless of connection type;
					// only a different account or mode requires a new review.
					$options['pmc_enabled'] = ( $current_options['testmode'] ?? 'no' ) === $options['testmode']
						&& ( $current_options[ $prefix . 'publishable_key' ] ?? '' ) === $publishable_key
						? ( $current_options['pmc_enabled'] ?? 'no' ) : 'no';
				}
			} else {
				$options['pmc_enabled'] = 'connect' === $type ? 'yes' : 'no'; // When not connected via Connect OAuth, the PMC is disabled.
			}
			$should_default_optimized_checkout_on = $is_first_connection && get_option( 'wc_stripe_optimized_checkout_default_on' );
			// Clean up the option.
			delete_option( 'wc_stripe_optimized_checkout_default_on' );
			if ( 'app' === $type ) {
				$options[ $prefix . 'refresh_token' ] = $result->refreshToken; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			}

			// While we are at it, let's also clear the account_id and
			// test_account_id if present.
			unset( $options['account_id'] );
			unset( $options['test_account_id'] );

			$options = WC_Stripe::get_instance()->webhook_settings->decommission_for_key_change( $current_options, $options, [ $mode ] );

			WC_Stripe_Database_Cache::delete( WC_Stripe_API::INVALID_API_KEY_ERROR_COUNT_CACHE_KEY );
			WC_Stripe_Helper::update_main_stripe_settings( $options );

			// Similar to what we do for webhooks, we save some stats to help debug oauth problems.
			update_option( 'wc_stripe_' . $prefix . 'oauth_updated_at', time() );
			update_option( 'wc_stripe_' . $prefix . 'oauth_failed_attempts', 0 );
			update_option( 'wc_stripe_' . $prefix . 'oauth_last_failed_at', '' );

			$this->clear_caches_after_key_update();

			if ( 'connect' === $type && $should_default_optimized_checkout_on && ! array_key_exists( 'optimized_checkout_element', $current_options ) ) {
				$options['optimized_checkout_element'] = 'yes';
				WC_Stripe_Helper::update_main_stripe_settings( $options );
			}

			if ( $is_verbose_debug_mode_enabled ) {
				WC_Stripe_Logger::debug(
					'OAuth: Plugin settings updated',
					[
						'current_stripe_api_key' => WC_Stripe_API::get_masked_secret_key(),
						'connect_mode'           => $mode,
						'connect_type'           => $type,
						'options'                => self::redact_sensitive_data( $options ),
					]
				);
			}

			if ( 'app' === $type ) {
				// Stripe App OAuth access_tokens expire after 1 hour:
				// https://docs.stripe.com/stripe-apps/api-authentication/oauth#refresh-access-token
				$this->schedule_connection_refresh();
			} else {
				// Make sure that all refresh actions are cancelled if they haven't connected via the app.
				$this->unschedule_connection_refresh();
			}

			// For new installs the legacy gateway gets instantiated because there is no settings in
			// the DB yet; the rest of this method and its hooks expect the UPE gateway.
			WC_Stripe::get_instance()->get_main_stripe_gateway();

			// If pmc_enabled is not set (aka new install) or is not 'yes' (aka migration already done) we need to migrate the payment methods from the DB option to Stripe PMC API.
			// The migration is inert when the confirmation flow feature flag is enabled.
			if ( empty( $current_options ) || ! isset( $current_options['pmc_enabled'] ) || 'yes' !== $current_options['pmc_enabled'] ) {
				WC_Stripe_Payment_Method_Configurations::maybe_migrate_payment_methods_from_db_to_pmc( true );
			}

			// A live Standard-OAuth onboarding can also carry the account's test keys
			if ( 'connect' === $type && 'live' === $mode ) {
				$this->save_oauth_test_keys_alongside_live( $result );
			}

			// Configure webhooks last so errors stemming from unreachable test/local sites don't prevent other actions.
			try {
				// Automatically configure webhooks for the account now that we have the keys.
				WC_Stripe::get_instance()->webhook_settings->maybe_autoconfigure_webhooks( $is_test ? 'test' : 'live', true );
			} catch ( Exception $e ) {
				WC_Stripe_Logger::error(
					'OAuth: Failed to configure webhooks after saving keys',
					[
						'exception_message' => $e->getMessage(),
						'mode'              => $is_test ? 'test' : 'live',
						'connection_type'   => $type,
					]
				);
				return new WP_Error( 'wc_stripe_webhook_error', $e->getMessage() );
			} finally {
				// Ensure we reset the key before we do anything else.
				WC_Stripe_API::set_secret_key( '' );
			}

			// Default Adaptive Pricing on for first-time connections, now that webhooks have been
			// configured above. AP requires a working webhook endpoint, so this decision must run after
			// maybe_autoconfigure_webhooks()
			if ( 'connect' === $type && $should_default_optimized_checkout_on && ! array_key_exists( 'adaptive_pricing', $current_options ) ) {
				$ap_unavailable_reason = WC_Stripe_Helper::get_adaptive_pricing_account_unavailable_reason();
				if ( null === $ap_unavailable_reason ) {
					$settings                     = WC_Stripe_Helper::get_stripe_settings();
					$settings['adaptive_pricing'] = 'yes';
					WC_Stripe_Helper::update_main_stripe_settings( $settings );
				} else {
					WC_Stripe_Logger::info( 'OAuth: Not defaulting Adaptive Pricing on; it is not available for the connected account.' );
				}
				WC_Stripe_Helper::record_adaptive_pricing_default_tracks_event( 'connect', $ap_unavailable_reason );
			}

			return $result;
		}

		/**
		 * Persists the test-mode keys returned alongside a live Connect OAuth result.
		 *
		 * @param object $result OAuth result that may carry testPublishableKey/testSecretKey.
		 */
		private function save_oauth_test_keys_alongside_live( $result ): void {
			if ( ! $result instanceof stdClass || ! isset( $result->testPublishableKey, $result->testSecretKey ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
				return;
			}

			$test_publishable_key = $result->testPublishableKey; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			$test_secret_key      = $result->testSecretKey; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase

			if ( ! is_string( $test_publishable_key ) || '' === $test_publishable_key || ! is_string( $test_secret_key ) || '' === $test_secret_key ) {
				return;
			}

			$settings          = WC_Stripe_Helper::get_stripe_settings();
			$previous_settings = $settings;

			$settings['test_publishable_key'] = $test_publishable_key;
			$settings['test_secret_key']      = $test_secret_key;
			$settings['test_connection_type'] = 'connect';

			$settings = WC_Stripe::get_instance()->webhook_settings->decommission_for_key_change( $previous_settings, $settings, [ 'test' ] );

			WC_Stripe_Helper::update_main_stripe_settings( $settings );

			update_option( 'wc_stripe_test_oauth_updated_at', time() );
			update_option( 'wc_stripe_test_oauth_failed_attempts', 0 );
			update_option( 'wc_stripe_test_oauth_last_failed_at', '' );

			try {
				WC_Stripe::get_instance()->webhook_settings->maybe_autoconfigure_webhooks( 'test', true );
			} catch ( Exception $e ) {
				WC_Stripe_Logger::error( 'OAuth: Failed to configure test webhooks during dual-fetch: ' . $e->getMessage() );
			} finally {
				WC_Stripe_API::set_secret_key( '' );
			}
		}

		/**
		 * If user is reconnecting and there are existing settings data, return the value from the settings.
		 * Otherwise for new connections return 'yes' for `upe_checkout_experience_enabled` field.
		 */
		private function get_upe_checkout_experience_enabled() {
			$existing_stripe_settings = WC_Stripe_Helper::get_stripe_settings();

			if ( isset( $existing_stripe_settings['upe_checkout_experience_enabled'] ) ) {
				return $existing_stripe_settings['upe_checkout_experience_enabled'];
			}

			return 'yes';
		}

		/**
		 * Gets default Stripe settings
		 */
		private function get_default_stripe_config() {
			$result  = [];
			$gateway = new WC_Stripe_UPE_Payment_Gateway();
			foreach ( $gateway->form_fields as $key => $value ) {
				if ( isset( $value['default'] ) ) {
					$result[ $key ] = $value['default'];
				}
			}

			$result['upe_checkout_experience_enabled']           = 'yes';
			$result['upe_checkout_experience_accepted_payments'] = [ WC_Stripe_Payment_Methods::CARD, WC_Stripe_Payment_Methods::LINK ];

			return $result;
		}

		/**
		 * Determines if the store is connected to Stripe.
		 *
		 * @param string $mode Optional. The mode to check. 'live' or 'test' - if not provided, the currently enabled mode will be checked.
		 * @return bool True if connected, false otherwise.
		 */
		public function is_connected( $mode = null ) {
			return WC_Stripe_Helper::is_connected( $mode );
		}

		/**
		 * Determines if the store is connected to Stripe via OAuth.
		 *
		 * @param string $mode Optional. The mode to check. 'live' or 'test' (default: 'live').
		 * @return bool True if connected via OAuth, false otherwise.
		 */
		public function is_connected_via_oauth( $mode = 'live' ) {
			if ( ! $this->is_connected( $mode ) ) {
				return false;
			}

			return in_array( $this->get_connection_type( $mode ), [ 'connect', 'app' ], true );
		}

		/**
		 * Determines if the store is using a Stripe App OAuth connection.
		 *
		 * @since 8.6.0
		 *
		 * @param string $mode Optional. The mode to check. 'live' | 'test' | null (default: null).
		 * @return bool True if connected via Stripe App OAuth, false otherwise.
		 */
		public function is_connected_via_app_oauth( $mode = null ) {
			// If the mode is not provided, we'll check the current mode.
			if ( is_null( $mode ) ) {
				$mode = WC_Stripe_Mode::is_test() ? 'test' : 'live';
			}

			return 'app' === $this->get_connection_type( $mode );
		}

		/**
		 * Fetches the connection type for the account.
		 *
		 * @param string $mode The account mode. 'live' or 'test'.
		 * @return string The connection type. 'connect', 'app', or ''.
		 */
		public function get_connection_type( $mode ) {
			$options = WC_Stripe_Helper::get_stripe_settings();
			$key     = 'test' === $mode ? 'test_connection_type' : 'connection_type';

			return isset( $options[ $key ] ) ? $options[ $key ] : '';
		}

		/**
		 * Deauthorizes the current mode's Connect OAuth connection via the WooCommerce
		 * Connect Server, revoking the platform-issued API keys on Stripe's side.
		 *
		 * Only 'connect' type connections are revocable.
		 *
		 * Local disconnection can proceed on failure, but the caller must surface any
		 * unconfirmed revocations before the credentials needed to retry are cleared.
		 *
		 * @since 11.3.0
		 *
		 * @return array<string, bool> Whether revocation was confirmed for the current Connect mode.
		 */
		public function deauthorize_oauth_connections() {
			$mode = WC_Stripe_Mode::is_test() ? 'test' : 'live';
			if ( 'connect' !== $this->get_connection_type( $mode ) ) {
				return [];
			}

			$settings   = WC_Stripe_Helper::get_stripe_settings();
			$prefix     = 'test' === $mode ? 'test_' : '';
			$secret_key = $settings[ $prefix . 'secret_key' ] ?? '';
			$account    = WC_Stripe::get_instance()->account->get_cached_account_data( $mode );
			$account_id = $account['id'] ?? '';

			if ( ! $secret_key || ! $account_id ) {
				WC_Stripe_Logger::error( "OAuth: Unable to deauthorize the {$mode} connection; the " . ( $secret_key ? 'account ID' : 'secret key' ) . ' is unavailable.' );
				return [ $mode => false ];
			}

			$response = $this->api->deauthorize_account( $account_id, $secret_key );

			if ( is_wp_error( $response ) ) {
				WC_Stripe_Logger::error( "OAuth: Failed to deauthorize the {$mode} connection for {$account_id}: " . $response->get_error_message() );
			} else {
				WC_Stripe_Logger::info( "OAuth: Deauthorized the {$mode} connection for {$account_id}." );
			}

			return [ $mode => ! is_wp_error( $response ) ];
		}

		/**
		 * Records a Tracks event after we try to process the keys returned from Stripe.
		 *
		 * @param string|int|null $error_code      The error code if the connection had an error. Null if no error occurred.
		 * @param string          $connection_type The connection type.
		 * @param string          $mode            The connection mode. Either 'live' or 'test'.
		 */
		private function record_account_connect_tracks_event( $error_code, string $connection_type, string $mode ): void {
			if ( ! WC_Stripe_Tracks::is_tracking_enabled() ) {
				return;
			}

			$event_props = [
				'connection_type' => $connection_type,
				// Intentionally override `is_test_mode` based on $mode rather than on the current site mode.
				'is_test_mode'    => 'live' !== $mode,
			];

			// Include the account ID if we have it, as some errors occur after the keys have been saved.
			$account_data = WC_Stripe::get_instance()->account->get_cached_account_data( $mode );
			if ( is_string( $account_data['id'] ?? null ) ) {
				$event_props['account_id'] = $account_data['id'];
			}

			if ( null !== $error_code ) {
				$event_props['error_code'] = $error_code;
			}

			$event_props = WC_Stripe_Tracks::add_default_event_properties( $event_props );

			$event_name = null === $error_code ? 'wcstripe_stripe_connected' : 'wcstripe_stripe_connect_error';

			// We're recording this directly instead of queueing it because
			// a queue wouldn't be processed due to the redirect that comes after.
			WC_Stripe_Tracks::record_direct_event( $event_name, $event_props );
		}

		/**
		 * Schedules the App OAuth connection refresh.
		 *
		 * @since 8.6.0
		 */
		private function schedule_connection_refresh() {
			if ( ! $this->is_connected_via_app_oauth() ) {
				return;
			}

			/**
			 * Filters the frequency with which the App OAuth connection should be refreshed.
			 * Access tokens expire in 1 hour, and there seem to be no way to customize that from the Stripe Dashboard:
			 * https://docs.stripe.com/stripe-apps/api-authentication/oauth#refresh-access-token
			 * We schedule the connection refresh every 55 minutues.
			 *
			 * @param int $interval refresh interval
			 *
			 * @since 8.6.0
			 */
			$interval = apply_filters( 'wc_stripe_connection_refresh_interval', HOUR_IN_SECONDS - 5 * MINUTE_IN_SECONDS );

			// Make sure that all refresh actions are cancelled before scheduling it.
			$this->unschedule_connection_refresh();

			as_schedule_single_action( time() + $interval, 'wc_stripe_refresh_connection', [], WC_Stripe_Action_Scheduler_Service::GROUP_ID, false, 0 );
		}

		/**
		 * Unschedules the App OAuth connection refresh.
		 *
		 * @since 8.6.0
		 */
		protected function unschedule_connection_refresh() {
			as_unschedule_all_actions( 'wc_stripe_refresh_connection', [], WC_Stripe_Action_Scheduler_Service::GROUP_ID );
		}

		/**
		 * Refreshes the App OAuth access_token via the Woo Connect Server.
		 *
		 * @since 8.6.0
		 */
		public function refresh_connection() {
			$result = WC_Stripe_Payment_Method_Configurations::with_sync_settings_lock(
				function () {
					$this->refresh_connection_credentials();
				}
			);
			if ( is_wp_error( $result ) ) {
				// No token was exchanged, so a short retry can safely use the current refresh token.
				as_schedule_single_action( time() + MINUTE_IN_SECONDS, 'wc_stripe_refresh_connection', [], WC_Stripe_Action_Scheduler_Service::GROUP_ID );
			}
		}

		/**
		 * The enclosing lock prevents rotating tokens until their settings write can proceed.
		 *
		 * @since x.x.x
		 * @return void
		 */
		private function refresh_connection_credentials() {
			if ( ! $this->is_connected_via_app_oauth() ) {
				return;
			}

			$options       = WC_Stripe_Helper::get_stripe_settings();
			$mode          = WC_Stripe_Mode::is_test() ? 'test' : 'live';
			$prefix        = 'test' === $mode ? 'test_' : '';
			$refresh_token = $options[ $prefix . 'refresh_token' ];

			$retries = get_option( 'wc_stripe_' . $prefix . 'oauth_failed_attempts', 0 ) + 1;

			$response = $this->api->refresh_stripe_app_oauth_keys( $refresh_token, $mode );
			if ( ! is_wp_error( $response ) ) {
				$response = $this->save_refreshed_stripe_keys( $response, $mode );
			}

			if ( is_wp_error( $response ) ) {
				if ( $this->is_terminal_oauth_error( $response ) ) {
					$this->handle_terminal_refresh_failure( $prefix, $response );
					return;
				}

				update_option( 'wc_stripe_' . $prefix . 'oauth_failed_attempts', $retries );
				update_option( 'wc_stripe_' . $prefix . 'oauth_last_failed_at', time() );

				WC_Stripe_Logger::error( 'OAuth connection refresh failed.', [ 'response' => $response ] );

				// If after 10 attempts we are unable to refresh the connection keys, we don't re-schedule anymore,
				// in this case an error message is show in the account status indicating that the API keys are not
				// valid and that a reconnection is necessary.
				if ( $retries < 10 ) {
					// Re-schedule the connection refresh
					$this->schedule_connection_refresh();
				}
			}

			// save_refreshed_stripe_keys() schedules a connection_refresh after saving the keys,
			// we don't need to do it explicitly here.
		}

		/**
		 * Token rotation must not change merchant preferences or replace webhook endpoints.
		 *
		 * @since x.x.x
		 * @param mixed  $result Refresh response from the Connect server.
		 * @param string $mode Connection mode.
		 * @return stdClass|WP_Error
		 */
		private function save_refreshed_stripe_keys( $result, string $mode ) {
			if ( ! $result instanceof stdClass ) {
				return new WP_Error( 'invalid_credentials', 'Invalid credentials received from WooCommerce Connect server' );
			}

			$credential_fields = [
				'publishable_key' => 'publishableKey',
				'secret_key'      => 'secretKey',
				'refresh_token'   => 'refreshToken',
			];
			foreach ( $credential_fields as $field ) {
				if ( ! isset( $result->$field ) || ! is_string( $result->$field ) || '' === $result->$field ) {
					return new WP_Error( 'invalid_credentials', 'Invalid credentials received from WooCommerce Connect server' );
				}
			}

			$prefix = 'test' === $mode ? 'test_' : '';
			// The token exchange can be slow; preserve settings saved while it was in flight.
			$settings           = WC_Stripe_Helper::get_stripe_settings();
			$webhook_data       = $settings[ $prefix . 'webhook_data' ] ?? null;
			$current_secret_key = $settings[ $prefix . 'secret_key' ] ?? '';
			if ( is_array( $webhook_data ) && ( $webhook_data['secret'] ?? null ) === $current_secret_key ) {
				// Status checks must use the rotated key. A differing key may belong to an old account awaiting cleanup.
				unset( $settings[ $prefix . 'webhook_data' ]['secret'] );
			}
			foreach ( $credential_fields as $setting => $field ) {
				$settings[ $prefix . $setting ] = $result->$field;
			}

			WC_Stripe_Database_Cache::delete( WC_Stripe_API::INVALID_API_KEY_ERROR_COUNT_CACHE_KEY );
			$previous_refreshing_blog_id = self::$refreshing_blog_id;
			self::$refreshing_blog_id    = get_current_blog_id();
			try {
				WC_Stripe::get_instance()->update_settings( $settings );
			} finally {
				self::$refreshing_blog_id = $previous_refreshing_blog_id;
				WC_Stripe_API::set_secret_key( '' );
			}

			update_option( 'wc_stripe_' . $prefix . 'oauth_updated_at', time() );
			update_option( 'wc_stripe_' . $prefix . 'oauth_failed_attempts', 0 );
			update_option( 'wc_stripe_' . $prefix . 'oauth_last_failed_at', '' );
			$this->clear_caches_after_key_update();
			$this->schedule_connection_refresh();

			if ( WC_Stripe_Helper::is_verbose_debug_mode_enabled() ) {
				WC_Stripe_Logger::debug(
					'OAuth: Refreshed account keys',
					[
						'current_stripe_api_key' => WC_Stripe_API::get_masked_secret_key(),
						'connect_mode'           => $mode,
						'connect_type'           => 'app',
					]
				);
			}

			return $result;
		}

		/**
		 * Determines whether a refresh failure is terminal — i.e. retrying can never succeed.
		 *
		 * @param WP_Error $error The error returned by the refresh request.
		 * @return bool True only when the forwarded Stripe error code is known to be terminal.
		 */
		private function is_terminal_oauth_error( WP_Error $error ): bool {
			$data = $error->get_error_data();

			if ( ! is_object( $data ) && ! is_array( $data ) ) {
				return false;
			}

			$data = (array) $data;
			$code = isset( $data['stripe_error_code'] ) ? $data['stripe_error_code'] : '';

			// invalid_grant means the refresh token is permanently dead and the merchant must
			// reconnect.
			return 'invalid_grant' === $code;
		}

		/**
		 * Handles a terminal refresh failure: stops the refresh loop and forces a reconnect.
		 *
		 * @param string   $prefix   The settings key prefix for the active mode ('' or 'test_').
		 * @param WP_Error $response The terminal error returned by the refresh request.
		 */
		private function handle_terminal_refresh_failure( string $prefix, WP_Error $response ): void {
			// The refresh token will never come back, so do not re-arm the periodic refresh.
			$this->unschedule_connection_refresh();

			// Mark the attempt budget as exhausted to keep parity with the "gave up after 10
			// tries" state the rest of the account-status messaging already expects.
			update_option( 'wc_stripe_' . $prefix . 'oauth_failed_attempts', 10 );
			update_option( 'wc_stripe_' . $prefix . 'oauth_last_failed_at', time() );

			WC_Stripe_Logger::error( 'OAuth connection refresh failed terminally; reconnection required.', [ 'response' => $response ] );

			WC_Stripe::get_instance()->account->clear_cache();
		}

		/**
		 * Redacts sensitive information from strings, arrays, or objects.
		 *
		 * @param string|array|object $data The string, array, or object to redact sensitive information from.
		 * @return string|array
		 */
		public static function redact_sensitive_data( $data ) {
			$sensitive_keys = [
				'_wpnonce',
				'state',
				'code',
				'secretKey',
				'testSecretKey',
				'refreshToken',
				'refresh_token',
				'test_refresh_token',
				'secret',
				'client_secret',
				'secret_key',
				'test_secret_key',
				'webhook_secret',
				'test_webhook_secret',
				'signing_secret',
			];

			if ( is_object( $data ) ) {
				// Handle objects (stdClass) by converting to array, processing, and returning as array.
				$data = (array) $data;
			}

			if ( is_array( $data ) ) {
				// Handle arrays recursively
				$redacted = [];
				foreach ( $data as $key => $value ) {
					if ( in_array( $key, $sensitive_keys, true ) && is_string( $value ) && ! empty( $value ) ) {
						$redacted[ $key ] = self::redact_string( $value );
					} else {
						$redacted[ $key ] = self::redact_sensitive_data( $value );
					}
				}
				return $redacted;
			}

			if ( is_string( $data ) ) {
				// Handle a form-urlencoded string (like an URI or form payload).
				foreach ( $sensitive_keys as $key ) {
					$data = preg_replace_callback(
						'/([?&]' . preg_quote( $key, '/' ) . '=)([^&#]*)/i',
						function ( $matches ) {
							$value = $matches[2];
							if ( strlen( $value ) > 0 ) {
								return $matches[1] . self::redact_string( $value );
							}
							return $matches[0];
						},
						$data
					);
				}
			}

			return $data;
		}

		/**
		 * Redacts a string to: 3 periods and the last 4 characters in square brackets.
		 *
		 * @param string $string The string to redact.
		 * @return string
		 */
		public static function redact_string( $string ) {
			$len = strlen( $string );
			if ( $len > 15 ) {
				return substr( $string, 0, 8 ) . '...' . substr( $string, -6 );
			}
			if ( $len > 9 ) {
				// This applies only to wp nonces.
				return substr( $string, 0, 3 ) . '...' . substr( $string, -3 );
			}

			// This should never be the case, as the shortest strings are 10 chars long (wp nonces).
			return '[REDACTED]';
		}
	}
}
