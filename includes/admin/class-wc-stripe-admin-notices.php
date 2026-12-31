<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class that represents admin notices.
 *
 * @since 4.1.0
 */
class WC_Stripe_Admin_Notices {
	/**
	 * Stripe customer page base URL.
	 *
	 * @var string
	 */
	private const STRIPE_CUSTOMER_PAGE_BASE_URL = 'https://dashboard.stripe.com/customers/';

	/**
	 * Meta key name to store the subscription detachment notice status.
	 *
	 * @var string
	 */
	protected const DETACHED_NOTICE_DISMISSED_META = '_wc_stripe_subscription_detached_notice_dismissed';

	/**
	 * Product-update URL linked from the OCS/AP 10.8 "now active" notices.
	 *
	 * @var string
	 */
	private const OCS_AP_PRODUCT_UPDATE_URL = 'https://woocommerce.com/product-update/stripe-for-woocommerce-10-8-0';

	/**
	 * Server-side visibility flags, written by WC_Stripe_OCS_AP_Default_On_Update,
	 * that gate the OCS/AP 10.8 "now active" notices.
	 *
	 * @var string
	 */
	private const SHOW_OCS_AP_BANNER_OPTION   = 'wc_stripe_show_ocs_ap_banner';
	private const SHOW_AP_ONLY_BANNER_OPTION  = 'wc_stripe_show_ap_only_banner';
	private const SHOW_OCS_ONLY_BANNER_OPTION = 'wc_stripe_show_ocs_only_banner';

	/**
	 * Notices (array)
	 *
	 * @var array
	 */
	public $notices = [];

	/**
	 * Constructor
	 *
	 * @since 4.1.0
	 */
	public function __construct() {
		add_action( 'admin_notices', [ $this, 'admin_notices' ] );
		add_action( 'wp_loaded', [ $this, 'hide_notices' ] );
	}

	/**
	 * Allow this class and other classes to add slug keyed notices (to avoid duplication).
	 *
	 * @since 1.0.0
	 * @version 4.0.0
	 *
	 * @param string $slug        The notice slug.
	 * @param string $class       The notice CSS class.
	 * @param string $message     The notice message.
	 * @param bool   $dismissible Whether the notice is dismissible.
	 * @param array  $actions     Optional action buttons.
	 * @param array  $css_rules   Optional CSS rules.
	 *
	 * @return void
	 */
	public function add_admin_notice( $slug, $class, $message, $dismissible = false, $actions = [], array $css_rules = [] ) {
		$this->notices[ $slug ] = [
			'class'       => $class,
			'message'     => $message,
			'dismissible' => $dismissible,
			'actions'     => $actions,
			'css_rules'   => $css_rules,
		];
	}

	/**
	 * Display any notices we've collected thus far.
	 *
	 * @since 1.0.0
	 * @version 4.0.0
	 *
	 * @return void
	 */
	public function admin_notices() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		$this->check_express_checkout_password_cleanup();

		// Stripe API outage detection. Runs first so other environment checks
		// can suppress notices that would be misleading during an outage.
		$this->check_api_outage();
		$this->check_oauth_deauthorization();

		// Main Stripe payment method.
		$this->stripe_check_environment();

		// All other payment methods.
		$this->payment_methods_check_environment();

		// Check for merchants affected by ECE button location bug.
		// https://github.com/woocommerce/woocommerce-gateway-stripe/issues/4861
		$this->check_express_checkout_location();

		// "Now active" notices for the OCS + Adaptive Pricing 10.8 default-on rollout.
		$this->check_ocs_ap_update_notices();

		// Check for subscriptions detached from the customer.
		if ( WC_Stripe_Subscriptions_Helper::is_subscriptions_enabled() ) {
			$this->subscription_check_detachment();
			$this->subscription_check_detachment_bulk_action();
			$this->check_radar_blocked_renewals();
		}

		foreach ( (array) $this->notices as $notice_key => $notice ) {
			$actions     = $notice['actions'] ?? [];
			$div_style   = 'position:relative;';
			$has_actions = count( $actions ) > 0;
			if ( $has_actions ) {
				// If there are actions, we need to make sure the div can contain them.
				$div_style .= 'overflow: auto;';
			}
			if ( is_array( $notice['css_rules'] ?? null ) && [] !== $notice['css_rules'] ) {
				echo '<style type="text/css">';
				foreach ( $notice['css_rules'] as $css_rule ) {
					echo esc_html( $css_rule ) . PHP_EOL;
				}
				echo '</style>';
			}

			echo '<div class="' . esc_attr( $notice['class'] ) . '" style="' . esc_attr( $div_style ) . '">';

			if ( $notice['dismissible'] ) {
				?>
				<a href="<?php echo esc_url( wp_nonce_url( add_query_arg( 'wc-stripe-hide-notice', $notice_key ), 'wc_stripe_hide_notices_nonce', '_wc_stripe_notice_nonce' ) ); ?>" class="woocommerce-message-close notice-dismiss" style="position:relative;float:right;padding:9px 0 9px 9px;text-decoration:none;"></a>
				<?php
			}

			echo '<p>';
			echo wp_kses(
				$notice['message'],
				[
					'a'      => [
						'href'   => [],
						'rel'    => [],
						'target' => [],
					],
					'strong' => [],
					'br'     => [],
					'img'    => [
						'src'   => [],
						'alt'   => [],
						'style' => [],
					],
				]
			);
			echo '</p>';

			if ( $has_actions ) {
				foreach ( $actions as $action ) {
					echo wp_kses(
						$action,
						[
							'a' => [
								'class'  => [],
								'href'   => [],
								'rel'    => [],
								'style'  => [],
								'target' => [],
							],
						]
					);
				}
			}

			echo '</div>';
		}
	}

	private function check_oauth_deauthorization(): void {
		if ( ! isset( $_GET['page'], $_GET['section'] ) || 'wc-settings' !== $_GET['page'] || 'stripe' !== $_GET['section'] ) {
			return;
		}

		$failed_modes = array_values( array_intersect( [ 'live', 'test' ], (array) get_option( 'wc_stripe_oauth_deauthorization_failed_modes', [] ) ) );
		if ( ! $failed_modes ) {
			return;
		}

		$messages = [
			'live' => __( 'Stripe has been disconnected from your store, however we could not confirm that the live API keys were revoked. These keys may still be active.', 'woocommerce-gateway-stripe' ),
			'test' => __( 'Stripe has been disconnected from your store, however we could not confirm that the test API keys were revoked. These keys may still be active.', 'woocommerce-gateway-stripe' ),
			'both' => __( 'Stripe has been disconnected from your store, however we could not confirm that the live and test API keys were revoked. These keys may still be active.', 'woocommerce-gateway-stripe' ),
		];
		$message  = '<strong>' . esc_html__( 'Stripe disconnected - API key revocation unconfirmed', 'woocommerce-gateway-stripe' ) . '</strong><br>';
		$message .= esc_html( $messages[ count( $failed_modes ) > 1 ? 'both' : $failed_modes[0] ] );

		$this->add_admin_notice(
			'oauth_deauthorization',
			'notice notice-warning',
			$message,
			true,
			[ WC_Stripe_Helper::get_external_link( 'https://woocommerce.com/my-account/contact-support/?select=18627', __( 'Get support', 'woocommerce-gateway-stripe' ), 'button' ) ]
		);
	}

	/**
	 * Displays the completed express checkout password cleanup notice to administrators.
	 *
	 * @return void
	 */
	public function check_express_checkout_password_cleanup(): void {
		if ( ! current_user_can( 'manage_options' ) || ! WC_Stripe_Express_Checkout_Password_Cleanup::should_show_notice() ) {
			return;
		}

		$result  = WC_Stripe_Express_Checkout_Password_Cleanup::get_cleanup_result();
		$message = __( 'WooCommerce Stripe removed account password data from order records.', 'woocommerce-gateway-stripe' );
		if ( $result['user_count'] > 0 ) {
			$message .= ' ' . sprintf(
				/* translators: %d: affected customer account count */
				_n( '%d customer account was identified as still using a password that appeared in the removed data.', '%d customer accounts were identified as still using a password that appeared in the removed data.', $result['user_count'], 'woocommerce-gateway-stripe' ),
				$result['user_count']
			);
		}
		$message .= ' ' . __( 'No customer passwords were reset.', 'woocommerce-gateway-stripe' );

		$this->add_admin_notice( 'express_checkout_password_cleanup', 'notice notice-warning', $message, true );
	}

	/**
	 * Points merchants at subscriptions that a Stripe Radar-blocked renewal left on hold, so they can ask the customer to pay.
	 *
	 * Shown on WooCommerce screens only, until dismissed or until no affected subscription is left.
	 *
	 * @since x.x.x
	 *
	 * @return void
	 */
	public function check_radar_blocked_renewals(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || ! function_exists( 'wc_get_screen_ids' ) || ! in_array( $screen->id, wc_get_screen_ids(), true ) ) {
			return;
		}

		$count = WC_Stripe_Radar_Blocked_Renewals::count_subscriptions_for_notice();
		if ( 0 === $count ) {
			return;
		}

		$message  = '<strong>' . esc_html__( 'Stripe subscription renewals need your attention', 'woocommerce-gateway-stripe' ) . '</strong><br>';
		$message .= esc_html(
			sprintf(
				/* translators: %d: number of subscriptions */
				_n(
					"%d subscription is on hold because Stripe Radar blocked the renewal payment; no further payment was attempted. To enable the customer to pay and reactivate their subscription, open the subscription's latest renewal order, copy the 'Customer payment page' link next to the order status, and share it directly with the customer.",
					"%d subscriptions are on hold because Stripe Radar blocked their renewal payments; no further payments were attempted. To enable each customer to pay and reactivate their subscription, open the subscription's latest renewal order, copy the 'Customer payment page' link next to the order status, and share it directly with the customer.",
					$count,
					'woocommerce-gateway-stripe'
				),
				$count
			)
		);

		$view_action = sprintf(
			'<a href="%s" class="button button-primary" style="margin:0 0 1em;">%s</a>',
			esc_url( WC_Stripe_Radar_Blocked_Renewals::get_list_table_url() ),
			esc_html__( 'View subscriptions', 'woocommerce-gateway-stripe' )
		);

		$this->add_admin_notice( 'radar_blocked_renewals', 'notice notice-warning', $message, true, [ $view_action ] );
	}

	/**
	 * Displays the legacy deprecation notice.
	 *
	 * @param string $plugin_file Plugin file.
	 *
	 * @return void
	 */
	public static function display_legacy_deprecation_notice( $plugin_file ) {
		return;
	}

	/**
	 * List of available payment methods.
	 *
	 * @since 4.1.0
	 * @return array
	 *
	 * @deprecated 10.3.0 This method will be removed in a future release.
	 */
	public function get_payment_methods() {
		return [];
	}

	/**
	 * The backup sanity check, in case the plugin is activated in a weird way,
	 * or the environment changes after activation. Also handles upgrade routines.
	 *
	 * @since 1.0.0
	 * @version 4.0.0
	 *
	 * @return void
	 */
	public function stripe_check_environment() {
		$show_style_notice         = get_option( 'wc_stripe_show_style_notice' );
		$show_ssl_notice           = get_option( 'wc_stripe_show_ssl_notice' );
		$show_keys_notice          = get_option( 'wc_stripe_show_keys_notice' );
		$show_3ds_notice           = get_option( 'wc_stripe_show_3ds_notice' );
		$show_phpver_notice        = get_option( 'wc_stripe_show_phpver_notice' );
		$show_wcver_notice         = get_option( 'wc_stripe_show_wcver_notice' );
		$show_curl_notice          = get_option( 'wc_stripe_show_curl_notice' );
		$show_sca_notice           = get_option( 'wc_stripe_show_sca_notice' );
		$changed_keys_notice       = get_option( 'wc_stripe_show_changed_keys_notice' );
		$legacy_deprecation_notice = get_option( 'wc_stripe_show_legacy_deprecation_notice' );
		$oauth_required_notice     = get_option( 'wc_stripe_oauth_required' );
		$options                   = WC_Stripe_Helper::get_stripe_settings();
		$testmode                  = WC_Stripe_Mode::is_test();
		$test_pub_key              = isset( $options['test_publishable_key'] ) ? $options['test_publishable_key'] : '';
		$test_secret_key           = isset( $options['test_secret_key'] ) ? $options['test_secret_key'] : '';
		$live_pub_key              = isset( $options['publishable_key'] ) ? $options['publishable_key'] : '';
		$live_secret_key           = isset( $options['secret_key'] ) ? $options['secret_key'] : '';
		$three_d_secure            = isset( $options['three_d_secure'] ) && 'yes' === $options['three_d_secure'];

		if ( isset( $options['enabled'] ) && 'yes' === $options['enabled'] ) {
			// Check if Stripe is in test mode.
			if ( $testmode ) {
				// phpcs:ignore
				$is_stripe_settings_page = isset( $_GET['page'], $_GET['section'] ) && 'wc-settings' === $_GET['page'] && 0 === strpos( $_GET['section'], 'stripe' );

				if ( $is_stripe_settings_page ) {
					$testmode_notice_message = sprintf(
						/* translators: 1) HTML strong open tag 2) HTML strong closing tag */
						__( '%1$sTest mode active:%2$s All transactions are simulated. Customers can\'t make real purchases through Stripe.', 'woocommerce-gateway-stripe' ),
						'<strong>',
						'</strong>'
					);

					$this->add_admin_notice( 'mode', 'notice notice-warning', $testmode_notice_message );
				}
			}

			if ( empty( $show_3ds_notice ) && $three_d_secure ) {
				$url = 'https://docs.stripe.com/payments/3d-secure/authentication-flow#three-ds-radar';

				$message = sprintf(
				/* translators: 1) HTML anchor open tag 2) HTML anchor closing tag */
					__( 'WooCommerce Stripe - We see that you had the "Require 3D secure when applicable" setting turned on. This setting is not available here anymore, because it is now replaced by Stripe Radar. You can learn more about it %1$shere%2$s ', 'woocommerce-gateway-stripe' ),
					'<a href="' . $url . '" target="_blank">',
					'</a>'
				);

				$this->add_admin_notice( '3ds', 'notice notice-warning', $message, true );
			}

			// Show separate per-mode notices so merchants can take the appropriate action.
			foreach ( [ 'live', 'test' ] as $mode ) {
				if ( 'yes' !== get_option( WC_Stripe_Webhook_Settings::get_webhook_missing_notice_option( $mode ) ) ) {
					continue;
				}

				$this->add_admin_notice( 'webhook_missing_' . $mode, 'notice notice-error', $this->get_webhook_missing_notice_message( $mode ), true );
			}

			foreach ( [ 'live', 'test' ] as $mode ) {
				if ( 'yes' !== get_option( WC_Stripe_Webhook_Settings::get_webhook_manual_secret_notice_option( $mode ) ) ) {
					continue;
				}

				$this->add_admin_notice( 'webhook_manual_secret_' . $mode, 'notice notice-warning', $this->get_webhook_manual_secret_notice_message( $mode ), true );
			}

			if ( empty( $show_style_notice ) ) {
				$message = sprintf(
				/* translators: 1) HTML anchor open tag 2) HTML anchor closing tag */
					__( 'WooCommerce Stripe - We recently made changes to Stripe that may impact the appearance of your checkout. If your checkout has changed unexpectedly, please follow these %1$sinstructions%2$s to fix.', 'woocommerce-gateway-stripe' ),
					'<a href="https://woocommerce.com/document/stripe/admin-experience/new-checkout-experience/" target="_blank">',
					'</a>'
				);

				$this->add_admin_notice( 'style', 'notice notice-warning', $message, true );

				return;
			}

			// @codeCoverageIgnoreStart
			if ( empty( $show_phpver_notice ) ) {
				if ( version_compare( phpversion(), WC_STRIPE_MIN_PHP_VER, '<' ) ) {
					/* translators: 1) int version 2) int version */
					$message = __( 'WooCommerce Stripe - The minimum PHP version required for this plugin is %1$s. You are running %2$s.', 'woocommerce-gateway-stripe' );

					$this->add_admin_notice( 'phpver', 'error', sprintf( $message, WC_STRIPE_MIN_PHP_VER, phpversion() ), true );

					return;
				}
			}

			if ( empty( $show_wcver_notice ) ) {
				if ( WC_Stripe_Helper::is_wc_lt( WC_STRIPE_FUTURE_MIN_WC_VER ) ) {
					/* translators: 1) int version 2) int version */
					$message = __( 'WooCommerce Stripe - This is the last version of the plugin compatible with WooCommerce %1$s. All future versions of the plugin will require WooCommerce %2$s or greater.', 'woocommerce-gateway-stripe' );
					$this->add_admin_notice( 'wcver', 'notice notice-warning', sprintf( $message, WC_VERSION, WC_STRIPE_FUTURE_MIN_WC_VER ), true );
				}
			}

			if ( empty( $show_curl_notice ) ) {
				if ( ! function_exists( 'curl_init' ) ) {
					$this->add_admin_notice( 'curl', 'notice notice-warning', __( 'WooCommerce Stripe - cURL is not installed.', 'woocommerce-gateway-stripe' ), true );
				}
			}

			// @codeCoverageIgnoreEnd
			if ( empty( $show_keys_notice ) ) {
				$secret = WC_Stripe_API::get_secret_key();
				// phpcs:ignore
				$should_show_notice_on_page = ! ( isset( $_GET['page'], $_GET['section'] ) && 'wc-settings' === $_GET['page'] && 0 === strpos( $_GET['section'], 'stripe' ) );

				if ( empty( $secret ) && $should_show_notice_on_page ) {
					$setting_link = $this->get_setting_link();

					$notice_message = sprintf(
					/* translators: 1) HTML anchor open tag 2) HTML anchor closing tag */
						__( 'Stripe is almost ready. To get started, go to %1$syour settings%2$s and use the <strong>Configure Connection</strong> button to connect.', 'woocommerce-gateway-stripe' ),
						'<a href="' . $setting_link . '">',
						'</a>'
					);
					$this->add_admin_notice( 'keys', 'notice notice-warning', $notice_message, true );
				}

				// Check if keys are entered properly per live/test mode.
				if ( $testmode ) {
					$is_test_pub_key    = ! empty( $test_pub_key ) && preg_match( '/^pk_test_/', $test_pub_key );
					$is_test_secret_key = ! empty( $test_secret_key ) && preg_match( '/^[rs]k_test_/', $test_secret_key );
					if ( ! $is_test_pub_key || ! $is_test_secret_key ) {
						$setting_link = $this->get_setting_link();

						$notice_message = sprintf(
						/* translators: 1) HTML anchor open tag 2) HTML anchor closing tag */
							__( 'Stripe is in test mode however your API keys may not be valid. Please go to %1$syour settings%2$s and use the <strong>Configure Connection</strong> button to reconnect.', 'woocommerce-gateway-stripe' ),
							'<a href="' . $setting_link . '">',
							'</a>'
						);

						$this->add_admin_notice( 'keys', 'notice notice-error', $notice_message, true );
					}
				} else {
					$is_live_pub_key    = ! empty( $live_pub_key ) && preg_match( '/^pk_live_/', $live_pub_key );
					$is_live_secret_key = ! empty( $live_secret_key ) && preg_match( '/^[rs]k_live_/', $live_secret_key );
					if ( ! $is_live_pub_key || ! $is_live_secret_key ) {
						$setting_link = $this->get_setting_link();

						$message = sprintf(
						/* translators: 1) HTML anchor open tag 2) HTML anchor closing tag */
							__( 'Stripe is in live mode however your API keys may not be valid. Please go to %1$syour settings%2$s and use the <strong>Configure Connection</strong> button to reconnect.', 'woocommerce-gateway-stripe' ),
							'<a href="' . $setting_link . '">',
							'</a>'
						);

						$this->add_admin_notice( 'keys', 'notice notice-error', $message, true );
					}
				}

				// Check if Stripe Account data was successfully fetched. Skip when
				// an outage is in progress: empty account data is the expected
				// symptom and the outage notice already explains it.
				$account_data = WC_Stripe::get_instance()->account->get_cached_account_data();
				if ( ! empty( $secret ) && empty( $account_data ) && ! WC_Stripe_API_Outage_Status::is_in_outage() ) {
					$setting_link = $this->get_setting_link();

					$message = sprintf(
					/* translators: 1) HTML anchor open tag 2) HTML anchor closing tag */
						__( 'Your customers cannot use Stripe on checkout, because we couldn\'t connect to your account. Please go to %1$syour settings%2$s and use the <strong>Configure Connection</strong> button to connect.', 'woocommerce-gateway-stripe' ),
						'<a href="' . $setting_link . '">',
						'</a>'
					);

					$this->add_admin_notice( 'keys', 'notice notice-error', $message, true );
				}
			}

			if ( empty( $show_ssl_notice ) ) {
				// Show message if enabled and FORCE SSL is disabled and WordpressHTTPS plugin is not detected.
				if ( ! wc_checkout_is_https() ) {
					$message = sprintf(
					/* translators: 1) HTML anchor open tag 2) HTML anchor closing tag */
						__( 'Stripe is enabled, but a SSL certificate is not detected. Your checkout may not be secure! Please ensure your server has a valid %1$sSSL certificate%2$s.', 'woocommerce-gateway-stripe' ),
						'<a href="https://en.wikipedia.org/wiki/Transport_Layer_Security" target="_blank">',
						'</a>'
					);

					$this->add_admin_notice( 'ssl', 'notice notice-warning', $message, true );
				}
			}

			if ( empty( $show_sca_notice ) ) {
				$message = sprintf(
				/* translators: 1) HTML anchor open tag 2) HTML anchor closing tag */
					__( 'Stripe is now ready for Strong Customer Authentication (SCA) and 3D Secure 2! %1$sRead about SCA%2$s.', 'woocommerce-gateway-stripe' ),
					'<a href="https://woocommerce.com/posts/introducing-strong-customer-authentication-sca/" target="_blank">',
					'</a>'
				);

				$this->add_admin_notice( 'sca', 'notice notice-success', $message, true );
			}

			if ( 'yes' === $changed_keys_notice ) {
				$message = sprintf(
				/* translators: 1) HTML anchor open tag 2) HTML anchor closing tag */
					__( 'Credentials used for the Stripe gateway have been changed. This might cause errors for existing customers and saved payment methods. %1$sClick here to learn more%2$s.', 'woocommerce-gateway-stripe' ),
					'<a href="https://woocommerce.com/document/stripe/customization/database-cleanup/" target="_blank">',
					'</a>'
				);

				$this->add_admin_notice( 'changed_keys', 'notice notice-warning', $message, true );
			}
		}
	}

	/**
	 * Builds the "webhook endpoint no longer exists" notice for a given mode.
	 *
	 * @param string $mode The Stripe mode, 'live' or 'test'.
	 * @return string The notice message, with the settings link filled in.
	 */
	private function get_webhook_missing_notice_message( string $mode ): string {
		$link_open  = '<a href="' . $this->get_setting_link() . '">';
		$link_close = '</a>';

		if ( 'live' === $mode ) {
			return sprintf(
				/* translators: 1) HTML anchor open tag 2) HTML anchor closing tag */
				__( 'WooCommerce Stripe - Your live-mode webhook endpoint saved in your settings no longer exists in your Stripe account, so live order updates from Stripe are not being received. Please %1$sre-configure your webhooks%2$s.', 'woocommerce-gateway-stripe' ),
				$link_open,
				$link_close
			);
		}

		return sprintf(
			/* translators: 1) HTML anchor open tag 2) HTML anchor closing tag */
			__( 'WooCommerce Stripe - Your test-mode webhook endpoint saved in your settings no longer exists in your Stripe account, so test order updates from Stripe are not being received. Please %1$sre-configure your webhooks%2$s.', 'woocommerce-gateway-stripe' ),
			$link_open,
			$link_close
		);
	}

	/**
	 * Builds the "automatic webhook reconfiguration skipped" notice for a given mode.
	 *
	 * @param string $mode The Stripe mode, 'live' or 'test'.
	 * @return string The notice message, with the settings link filled in.
	 */
	private function get_webhook_manual_secret_notice_message( string $mode ): string {
		$link_open  = '<a href="' . $this->get_setting_link() . '">';
		$link_close = '</a>';

		if ( 'live' === $mode ) {
			return sprintf(
				/* translators: 1) HTML anchor open tag 2) HTML anchor closing tag */
				__( 'WooCommerce Stripe - Automatic reconfiguration of your live-mode webhook was skipped because its signing secret in your settings was set manually. Please verify your live webhook configuration in the Stripe Dashboard, or %1$sre-configure your webhooks%2$s to let the plugin manage them.', 'woocommerce-gateway-stripe' ),
				$link_open,
				$link_close
			);
		}

		return sprintf(
			/* translators: 1) HTML anchor open tag 2) HTML anchor closing tag */
			__( 'WooCommerce Stripe - Automatic reconfiguration of your test-mode webhook was skipped because its signing secret in your settings was set manually. Please verify your test webhook configuration in the Stripe Dashboard, or %1$sre-configure your webhooks%2$s to let the plugin manage them.', 'woocommerce-gateway-stripe' ),
			$link_open,
			$link_close
		);
	}

	/**
	 * Surfaces a notice when the Stripe API appears to be experiencing an outage.
	 *
	 * The outage flag is set by WC_Stripe_API when requests fail with network
	 * errors, timeouts, or 5xx responses, and clears automatically when the
	 * transient expires (or earlier on the next successful response).
	 *
	 * @return void
	 */
	public function check_api_outage(): void {
		if ( ! WC_Stripe_API_Outage_Status::is_in_outage() ) {
			return;
		}

		// Suppress on local/development clones, where Stripe is often unreachable
		// for benign reasons and this non-dismissible notice would stick forever.
		// Staging is kept: those sites usually have internet, so an outage is real.
		if ( in_array( $this->get_environment_type(), [ 'local', 'development' ], true ) ) {
			return;
		}

		$message = sprintf(
			/* translators: 1) HTML strong open tag 2) HTML strong closing tag */
			__( '%1$sStripe is temporarily unreachable.%2$s Payments and account updates may not go through until the connection is restored. This notice will clear automatically once requests start succeeding again.', 'woocommerce-gateway-stripe' ),
			'<strong>',
			'</strong>'
		);

		$this->add_admin_notice( 'api_outage', 'notice notice-warning', $message );
	}

	/**
	 * Wrapper around wp_get_environment_type().
	 *
	 * A test seam: wp_get_environment_type() memoizes in a static and can't be
	 * varied between test cases.
	 *
	 * @return string One of 'local', 'development', 'staging', 'production'.
	 */
	protected function get_environment_type(): string {
		return wp_get_environment_type();
	}

	/**
	 * Environment check for all other payment methods.
	 *
	 * @since 4.1.0
	 *
	 * @return void
	 */
	public function payment_methods_check_environment() {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$is_stripe_settings_page = isset( $_GET['page'], $_GET['section'] ) && 'wc-settings' === $_GET['page'] && 'stripe' === $_GET['section'];

		if ( $is_stripe_settings_page ) {
			return;
		}

		$show_notice = get_option( 'wc_stripe_show_upe_payment_methods_notice' );
		if ( 'no' === $show_notice ) {
			return;
		}

		$gateway = WC_Stripe::get_instance()->get_main_stripe_gateway();
		if ( ! $gateway instanceof WC_Stripe_UPE_Payment_Gateway || ! $gateway->is_enabled() ) {
			return;
		}

		$available_store_currencies = WC_Stripe_Helper::get_available_store_currencies();
		if ( empty( $available_store_currencies ) ) {
			return;
		}

		$currency_messages = '';

		foreach ( $gateway->get_upe_enabled_payment_method_ids() as $payment_method_id ) {
			if ( ! isset( $gateway->payment_methods[ $payment_method_id ] ) ) {
				continue;
			}

			$upe_method = $gateway->payment_methods[ $payment_method_id ];
			if ( ! $upe_method instanceof WC_Stripe_UPE_Payment_Method ) {
				continue;
			}

			$supported_currencies = $upe_method->get_supported_currencies();
			if ( null === $supported_currencies ) {
				continue;
			}

			if ( empty( array_intersect( $available_store_currencies, $supported_currencies ) ) ) {
				/* translators: %1$s Payment method, %2$s List of supported currencies */
				$currency_messages .= sprintf( __( '%1$s is enabled - it requires store currency to be %2$s<br>', 'woocommerce-gateway-stripe' ), $upe_method->get_label(), implode( ', ', $supported_currencies ) );
			}
		}

		if ( ! empty( $currency_messages ) ) {
			// If Adaptive Pricing is enabled, we should not show currency compatibility notices.
			// Note that we run these checks here because is_adaptive_pricing_available_for_account() can trigger API calls
			// when checking on webhook status.
			$settings = WC_Stripe_Helper::get_stripe_settings();
			if (
				WC_Stripe_Helper::is_checkout_sessions_available() &&
				'yes' === ( $settings['adaptive_pricing'] ?? 'no' ) &&
				WC_Stripe_Helper::is_adaptive_pricing_available_for_account()
			) {
				return;
			}

			$settings_url = admin_url( 'admin.php?page=wc-settings&tab=checkout&section=stripe&panel=methods' );

			$review_action = sprintf(
				'<a href="%s" class="button button-secondary" style="margin:1em 2em 0.5em 0;">%s</a>',
				esc_url( $settings_url ),
				__( 'Review Stripe payment method settings', 'woocommerce-gateway-stripe' )
			);

			$this->add_admin_notice( 'upe_payment_methods', 'notice notice-error', $currency_messages, true, [ $review_action ] );
		}
	}

	/**
	 * Checks if the merchant may have been affected by the ECE button location bug
	 * in versions 10.1.0–10.2.x and displays a notice if so.
	 *
	 * @since 10.4.0
	 *
	 * @return void
	 */
	public function check_express_checkout_location(): void {
		$show_notice = get_option( 'wc_stripe_show_ece_location_notice' );

		if ( 'yes' !== $show_notice ) {
			return;
		}

		$options = WC_Stripe_Helper::get_stripe_settings();
		$enabled = isset( $options['express_checkout'] ) && 'yes' === $options['express_checkout'];

		if ( ! $enabled ) {
			return;
		}

		// Absent locations mean the default placement; the notice only targets
		// stores that explicitly configured their locations.
		if ( ! isset( $options['express_checkout_button_locations'] ) ) {
			return;
		}

		// Read through the helper so a non-array value (every location unchecked) is
		// treated as disabled instead of a misconfiguration.
		$locations = ( new WC_Stripe_Express_Checkout_Helper() )->get_button_locations( 'apple_pay_google_pay' );

		$has_product  = in_array( 'product', $locations, true );
		$has_cart     = in_array( 'cart', $locations, true );
		$has_checkout = in_array( 'checkout', $locations, true );

		// We only need to show the notice if we have ( product + cart ) but not checkout, so return if we have anything else.
		if ( ! ( $has_product && $has_cart && ! $has_checkout ) ) {
			return;
		}

		$settings_url = admin_url( 'admin.php?page=wc-settings&tab=checkout&section=stripe&panel=methods&area=express_checkout' );

		$message = sprintf(
			/* translators: 1) HTML strong open tag 2) HTML strong closing tag 3) HTML line break tag */
			__( '%1$sAction Required: Review your Stripe express checkout settings.%2$s%3$sA recent update to the Stripe plugin may have unintentionally changed where Apple Pay and Google Pay buttons appear. Currently, they are active on the product and cart pages but not on the checkout page. Please review your express checkout settings to ensure your customers have the best checkout experience.', 'woocommerce-gateway-stripe' ),
			'<strong>',
			'</strong>',
			'<br>'
		);

		$review_action = sprintf(
			'<a href="%s" style="display:inline-block;margin:4px 4px 4px 0;">%s</a>',
			esc_url( $settings_url ),
			__( 'Review Settings', 'woocommerce-gateway-stripe' )
		);

		$this->add_admin_notice( 'ece_location', 'notice notice-warning', $message, true, [ $review_action ] );
	}

	/**
	 * Surfaces the "now active" notices for the OCS + Adaptive Pricing 10.8
	 * default-on rollout.
	 *
	 * The visibility options are written once by {@see WC_Stripe_OCS_AP_Default_On_Update}
	 * at upgrade time, which guarantees they are mutually exclusive.
	 *
	 * Shown across all WooCommerce admin screens so the message reaches merchants
	 * who never open the Stripe settings page.
	 *
	 * @since 10.8.0
	 *
	 * @return void
	 */
	public function check_ocs_ap_update_notices(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || ! function_exists( 'wc_get_screen_ids' ) || ! in_array( $screen->id, wc_get_screen_ids(), true ) ) {
			return;
		}

		$gateway       = WC_Stripe::get_instance()->get_main_stripe_gateway();
		$is_oc_enabled = $gateway->is_oc_enabled();
		$is_ap_enabled = 'yes' === $gateway->get_option( 'adaptive_pricing' );
		$is_india      = 'IN' === WC_Stripe::get_instance()->account->get_account_country();

		$css_rules    = [
			'.notice.wc-stripe-ocs-ap-notice p { padding-top: 1.25em; }',
		];
		$notice_class = 'notice notice-info wc-stripe-ocs-ap-notice';

		$stripe_logo_image = '<img src="' . esc_url( WC_STRIPE_PLUGIN_URL . '/assets/images/stripe-logo.svg' ) . '" alt="' . esc_attr__( 'Stripe logo', 'woocommerce-gateway-stripe' ) . '" style="float: right;" />';

		$learn_more_action = sprintf(
			'<a href="%s" class="button button-secondary" target="_blank" style="margin:1em 1em 0.5em 0;">%s</a>',
			esc_url( self::OCS_AP_PRODUCT_UPDATE_URL ),
			esc_html__( 'Learn more ↗', 'woocommerce-gateway-stripe' )
		);

		$review_action = sprintf(
			'<a href="%s" class="button button-primary" style="margin:1em 2em 0.5em 0;">%s</a>',
			$this->get_setting_link(),
			esc_html__( 'Review settings', 'woocommerce-gateway-stripe' )
		);

		// Don't include Review setting link when on the Stripe settings page.
		$is_stripe_settings_page = isset( $_GET['page'], $_GET['section'], $_GET['panel'] ) && 'wc-settings' === $_GET['page'] && 'stripe' === $_GET['section'] && 'settings' === $_GET['panel'];
		if ( $is_stripe_settings_page ) {
			$actions = [ $learn_more_action ];
		} else {
			$actions = [ $review_action, $learn_more_action ];
		}

		if ( $is_oc_enabled && $is_ap_enabled && ! $is_india && 'yes' === get_option( self::SHOW_OCS_AP_BANNER_OPTION, 'no' ) ) {
			$message = sprintf(
				/* translators: 1) Image tag 2) HTML strong open tag 3) HTML strong closing tag 4) HTML line break tag */
				__( '%1$s%2$sStripe Optimized Checkout Suite and Adaptive Pricing are now active%3$s%4$sYour checkout dynamically displays available payment methods most likely to drive conversions. International shoppers also see prices in their local currency, growing cross-border revenue by an average of 17.8%%.%4$s*Data is from Stripe global holdback study conducted in 2024', 'woocommerce-gateway-stripe' ),
				$stripe_logo_image,
				'<strong>',
				'</strong>',
				'<br><br>'
			);
			$this->add_admin_notice( 'ocs_ap_banner', $notice_class, $message, true, $actions, $css_rules );
			return;
		}

		if ( $is_oc_enabled && $is_ap_enabled && ! $is_india && 'yes' === get_option( self::SHOW_AP_ONLY_BANNER_OPTION, 'no' ) ) {
			$message = sprintf(
				/* translators: 1) Image tag 2) HTML strong open tag 3) HTML strong closing tag 4) HTML line break tag */
				__( "%1\$s%2\$sStripe Adaptive Pricing is now active%3\$s%4\$sYour checkout now shows prices in shoppers' local currency across 150+ countries, growing cross-border revenue by an average of 17.8%%. Stripe handles real-time exchange rates with no currency conversion fees.%4\$s*Data is from Stripe global holdback study conducted in 2024", 'woocommerce-gateway-stripe' ),
				$stripe_logo_image,
				'<strong>',
				'</strong>',
				'<br><br>'
			);
			$this->add_admin_notice( 'ap_only_banner', $notice_class, $message, true, $actions, $css_rules );
			return;
		}

		if ( $is_oc_enabled && ! $is_ap_enabled && 'yes' === get_option( self::SHOW_OCS_ONLY_BANNER_OPTION, 'no' ) ) {
			$message = sprintf(
				/* translators: 1) Image tag 2) HTML strong open tag 3) HTML strong closing tag 4) HTML line break tag */
				__( "%1\$s%2\$sStripe Optimized Checkout is now active%3\$s%4\$sYour checkout is optimized for sales by dynamically displaying the most relevant payment methods you've enabled for each customer.", 'woocommerce-gateway-stripe' ),
				$stripe_logo_image,
				'<strong>',
				'</strong>',
				'<br><br>'
			);
			$this->add_admin_notice( 'ocs_only_banner', $notice_class, $message, true, $actions, $css_rules );
			return;
		}
	}

	/**
	 * Adds a notice to the subscription details page if we are looking at an active subscription and the payment method has been detached.
	 *
	 * @return void
	 */
	public function subscription_check_detachment() {
		if ( ! WC_Stripe_Subscriptions_Helper::is_subscription_edit_page() ) {
			return;
		}

		global $theorder;

		$subscription = null;

		if ( isset( $theorder ) ) {
			$subscription = $theorder;
		} elseif ( ! empty( $GLOBALS['post']->ID ) ) { // If $theorder is empty (i.e. non-HPOS), fallback to using the global post object.
			$subscription = wcs_get_subscription( $GLOBALS['post']->ID );
		}

		if ( ! isset( $subscription ) || ! $subscription instanceof WC_Subscription ) {
			return;
		}

		if ( ! $subscription->has_status( [ 'active' ] ) ) {
			// Only show the notice for active subscriptions.
			return;
		}

		// If not detached but the user dismissed the notice prior, clear the meta so it can show if later detached.
		if ( ! WC_Stripe_Subscriptions_Helper::is_subscription_payment_method_detached( $subscription ) ) {
			if ( $subscription->get_meta( self::DETACHED_NOTICE_DISMISSED_META ) ) {
				$subscription->delete_meta_data( self::DETACHED_NOTICE_DISMISSED_META );
				$subscription->save_meta_data();
			}
			return;
		}

		if ( 'yes' === $subscription->get_meta( self::DETACHED_NOTICE_DISMISSED_META ) ) {
			return;
		}

		$customer_payment_method_link = sprintf(
			'<a href="%s">%s</a>',
			esc_url( $subscription->get_change_payment_method_url() ),
			esc_html(
				/* translators: this is a text for a link pointing to the customer's payment method page */
				__( 'Payment method page &rarr;', 'woocommerce-gateway-stripe' )
			)
		);
		$customer_stripe_page = WC_Stripe_Helper::get_external_link(
			WC_Stripe_Subscriptions_Helper::STRIPE_CUSTOMER_PAGE_BASE_URL . WC_Stripe_Order_Helper::get_instance()->get_stripe_customer_id( $subscription ),
			/* translators: this is a text for a link pointing to the customer's page on Stripe */
			__( 'Stripe customer page &rarr;', 'woocommerce-gateway-stripe' )
		);

		$detached_message  = __( 'The payment method for this subscription has been detached, <strong>preventing renewals</strong>. ', 'woocommerce-gateway-stripe' );
		$detached_message .= __( 'To fix this, either: <br />', 'woocommerce-gateway-stripe' );
		$detached_message .= __( '1) Share the payment method page link with the customer to update it: ', 'woocommerce-gateway-stripe' ) . $customer_payment_method_link . '<br />';
		$detached_message .= __( ' or <br />', 'woocommerce-gateway-stripe' );
		$detached_message .= __( "2) Manually update the payment method in the subscription's billing details using a valid payment method from the customer's Stripe account: ", 'woocommerce-gateway-stripe' ) . $customer_stripe_page . '<br />';
		$detached_message .= '<br />' . sprintf(
			/* translators: 1) HTML anchor open tag 2) HTML anchor closing tag 3) The already-translated title of the tool*/
			__( 'To list all your current subscriptions with payment methods detached, go to WooCommerce -> Status -> %1$sTools%2$s -> <strong>%3$s</strong>.', 'woocommerce-gateway-stripe' ),
			'<a href="' . esc_url( admin_url( 'admin.php?page=wc-status&tab=tools' ) ) . '">',
			'</a>',
			__( 'List Stripe subscriptions with detached payment method', 'woocommerce-gateway-stripe' ),
		);

		$this->add_admin_notice( 'subscription_detached', 'notice notice-error', $detached_message, true );
	}

	/**
	 * Add a notice to the admin area if there are subscriptions with payment method detached.
	 *
	 * @return void
	 */
	public function subscription_check_detachment_bulk_action() {
		if ( isset( $_REQUEST['detached-subscriptions'] ) && 'no' !== get_option( 'wc_stripe_show_subscription_detached_bulk_action_notice' ) ) {
			$notice_content = '<p>' . esc_html__( 'No detached subscriptions found.', 'woocommerce-gateway-stripe' ) . '</p>';
			$notice_class   = 'info';
			if ( ! empty( $_REQUEST['detached-subscriptions'] ) ) {
				$detached_subs_ids = explode( ',', sanitize_text_field( wp_unslash( $_REQUEST['detached-subscriptions'] ) ) );
				$subscriptions     = [];
				foreach ( $detached_subs_ids as $detached_sub_id ) {
					$detached_sub_id = absint( $detached_sub_id );
					$subscription    = wcs_get_subscription( $detached_sub_id );
					if ( ! $subscription instanceof WC_Subscription ) {
						continue;
					}
					$subscriptions[] = WC_Stripe_Subscriptions_Helper::get_detached_payment_data_from_subscription( $subscription );
				}
				$detached_messages = WC_Stripe_Subscriptions_Helper::build_subscriptions_detached_messages( $subscriptions );
				if ( ! empty( $detached_messages ) ) {
					$notice_content  = '<p>';
					$notice_content .= wp_kses(
						$detached_messages,
						[
							'a'      => [
								'href'   => [],
								'rel'    => [],
								'target' => [],
							],
							'strong' => [],
							'br'     => [],
						]
					);
					$notice_content .= '</p>';
					$notice_class    = 'error';
				}
			}
			$this->add_admin_notice( 'subscription_detached_bulk_action', 'notice notice-' . $notice_class, $notice_content, true );
		}
	}

	/**
	 * Hides any admin notices.
	 *
	 * @since 4.0.0
	 * @version 4.0.0
	 *
	 * @return void
	 */
	public function hide_notices() {
		if ( isset( $_GET['wc-stripe-hide-notice'] ) && isset( $_GET['_wc_stripe_notice_nonce'] ) ) {
			if ( ! wp_verify_nonce( wc_clean( wp_unslash( $_GET['_wc_stripe_notice_nonce'] ) ), 'wc_stripe_hide_notices_nonce' ) ) {
				wp_die( esc_html__( 'Action failed. Please refresh the page and retry.', 'woocommerce-gateway-stripe' ) );
			}

			if ( ! current_user_can( 'manage_woocommerce' ) ) {
				wp_die( esc_html__( 'Cheatin&#8217; huh?', 'woocommerce-gateway-stripe' ) );
			}

			$notice = wc_clean( wp_unslash( $_GET['wc-stripe-hide-notice'] ) );

			switch ( $notice ) {
				case 'oauth_deauthorization':
					delete_option( 'wc_stripe_oauth_deauthorization_failed_modes' );
					// Leaving the dismissal in the URL would hide a new failure on the next reload.
					if ( isset( $_SERVER['REQUEST_URI'] ) ) {
						if ( wp_safe_redirect( remove_query_arg( [ 'wc-stripe-hide-notice', '_wc_stripe_notice_nonce' ], esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) ) ) ) {
							exit;
						}
					}
					break;
				case 'style':
					update_option( 'wc_stripe_show_style_notice', 'no' );
					break;
				case 'phpver':
					update_option( 'wc_stripe_show_phpver_notice', 'no' );
					break;
				case 'wcver':
					update_option( 'wc_stripe_show_wcver_notice', 'no' );
					break;
				case 'curl':
					update_option( 'wc_stripe_show_curl_notice', 'no' );
					break;
				case 'ssl':
					update_option( 'wc_stripe_show_ssl_notice', 'no' );
					break;
				case 'keys':
					update_option( 'wc_stripe_show_keys_notice', 'no' );
					break;
				case '3ds':
					update_option( 'wc_stripe_show_3ds_notice', 'no' );
					break;
				case 'sofort':
					update_option( 'wc_stripe_show_sofort_notice', 'no' );
					update_option( 'wc_stripe_show_sofort_upe_notice', 'no' );
					break;
				case 'sca':
					update_option( 'wc_stripe_show_sca_notice', 'no' );
					break;
				case 'changed_keys':
					update_option( 'wc_stripe_show_changed_keys_notice', 'no' );
					break;
				case 'webhook_missing_live':
					delete_option( WC_Stripe_Webhook_Settings::get_webhook_missing_notice_option( 'live' ) );
					break;
				case 'webhook_missing_test':
					delete_option( WC_Stripe_Webhook_Settings::get_webhook_missing_notice_option( 'test' ) );
					break;
				case 'webhook_manual_secret_live':
					delete_option( WC_Stripe_Webhook_Settings::get_webhook_manual_secret_notice_option( 'live' ) );
					break;
				case 'webhook_manual_secret_test':
					delete_option( WC_Stripe_Webhook_Settings::get_webhook_manual_secret_notice_option( 'test' ) );
					break;
				case 'legacy_deprecation':
					update_option( 'wc_stripe_show_legacy_deprecation_notice', 'no' );
					break;
				case 'payment_methods':
					update_option( 'wc_stripe_show_payment_methods_notice', 'no' );
					break;
				case 'upe_payment_methods':
					update_option( 'wc_stripe_show_upe_payment_methods_notice', 'no' );
					break;
				case 'oauth_required':
					update_option( 'wc_stripe_show_oauth_required_notice', 'no' );
					break;
				case 'subscriptions':
					update_option( 'wc_stripe_show_subscriptions_notice', 'no' );
					break;
				case 'subscription_detached':
					// Non-HPOS uses `post`, HPOS uses `id` in URL query string to store post ID.
					$subscription_id = 0;
					if ( isset( $_REQUEST['post'] ) ) {
						$subscription_id = absint( wp_unslash( $_REQUEST['post'] ) );
					} elseif ( isset( $_REQUEST['id'] ) ) {
						$subscription_id = absint( wp_unslash( $_REQUEST['id'] ) );
					}
					if ( $subscription_id > 0 ) {
						$subscription = wcs_get_subscription( $subscription_id );
						if ( $subscription instanceof WC_Subscription ) {
							$subscription->update_meta_data( self::DETACHED_NOTICE_DISMISSED_META, 'yes' );
							$subscription->save_meta_data();
						}
					}
					if ( isset( $_SERVER['REQUEST_URI'] ) ) {
						wp_safe_redirect( remove_query_arg( [ 'wc-stripe-hide-notice', '_wc_stripe_notice_nonce' ], esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) ) );
					}
					break;
				case 'subscription_detached_bulk_action':
					update_option( 'wc_stripe_show_subscription_detached_bulk_action_notice', 'no' );

					// Redirect back to the current page without the query param to hide the notice to avoid issues.
					if ( isset( $_SERVER['REQUEST_URI'] ) ) {
						wp_safe_redirect( remove_query_arg( [ 'wc-stripe-hide-notice', '_wc_stripe_notice_nonce' ], esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) ) );
					}
					break;
				case 'ece_location':
					update_option( 'wc_stripe_show_ece_location_notice', 'no' );
					break;
				case 'radar_blocked_renewals':
					WC_Stripe_Radar_Blocked_Renewals::dismiss_notice();
					break;
				case 'express_checkout_password_cleanup':
					if ( current_user_can( 'manage_options' ) ) {
						WC_Stripe_Express_Checkout_Password_Cleanup::dismiss_notice();
					}
					break;
				case 'ocs_ap_banner':
					// The dismiss parameters stay in the URL, so a page refresh runs this again.
					$was_shown = 'yes' === get_option( self::SHOW_OCS_AP_BANNER_OPTION, 'no' );
					update_option( self::SHOW_OCS_AP_BANNER_OPTION, 'no' );
					if ( $was_shown ) {
						$this->record_ap_banner_dismissed_tracks_event( 'ocs_ap' );
					}
					break;
				case 'ap_only_banner':
					$was_shown = 'yes' === get_option( self::SHOW_AP_ONLY_BANNER_OPTION, 'no' );
					update_option( self::SHOW_AP_ONLY_BANNER_OPTION, 'no' );
					if ( $was_shown ) {
						$this->record_ap_banner_dismissed_tracks_event( 'ap_only' );
					}
					break;
				case 'ocs_only_banner':
					update_option( self::SHOW_OCS_ONLY_BANNER_OPTION, 'no' );
					break;
			}
		}
	}

	/**
	 * Records a Tracks event when the merchant dismisses an Adaptive Pricing "now active" notice.
	 *
	 * @since 11.2.0
	 *
	 * @param string $banner Which notice was dismissed: 'ocs_ap' or 'ap_only'.
	 * @return void
	 */
	private function record_ap_banner_dismissed_tracks_event( string $banner ): void {
		if ( ! function_exists( 'wc_admin_record_tracks_event' ) ) {
			return;
		}

		wc_admin_record_tracks_event(
			'wcstripe_ap_banner_dismissed',
			WC_Stripe_Tracks::add_default_event_properties( [ 'banner' => $banner ] )
		);
	}

	/**
	 * Get setting link.
	 *
	 * @since 1.0.0
	 *
	 * @return string Setting link
	 */
	public function get_setting_link() {
		return esc_url( admin_url( 'admin.php?page=wc-settings&tab=checkout&section=stripe&panel=settings' ) );
	}

	/**
	 * Saves options in order to hide notices based on the gateway's version.
	 *
	 * @since 4.3.0
	 *
	 * @return void
	 */
	public function stripe_updated() {
		wc_deprecated_function( __METHOD__, '10.8.0', 'WC_Stripe_Admin_Notices::check_update_notices()' );
		self::check_update_notices( get_option( 'wc_stripe_version' ) );
	}

	/**
	 * Check for any notices to display after an update.
	 *
	 * @param string $previous_version The previous version of the plugin.
	 *
	 * @since 10.8.0
	 *
	 * @return void
	 */
	public static function check_update_notices( $previous_version ): void {
		// Only show the style notice if the plugin was installed and older than 4.1.4.
		if ( empty( $previous_version ) || version_compare( $previous_version, '4.1.4', 'ge' ) ) {
			update_option( 'wc_stripe_show_style_notice', 'no' );
		}

		// Only show the SCA notice on pre-4.3.0 installs.
		if ( empty( $previous_version ) || version_compare( $previous_version, '4.3.0', 'ge' ) ) {
			update_option( 'wc_stripe_show_sca_notice', 'no' );
		}

		// Set the ECE location notice flag if upgrading from the affected version range (10.1.0–10.2.x).
		// A bug in these versions reset express checkout button locations during upgrade.
		$was_affected_version = ! empty( $previous_version )
			&& version_compare( $previous_version, '10.1.0', '>=' )
			&& version_compare( $previous_version, '10.4.0', '<' );

		if ( $was_affected_version && 'no' !== get_option( 'wc_stripe_show_ece_location_notice' ) ) {
			update_option( 'wc_stripe_show_ece_location_notice', 'yes' );
		}
	}
}
