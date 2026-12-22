<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly
}

/**
 * Log all things!
 *
 * @since 4.0.0
 * @version 4.0.0
 */
class WC_Stripe_Logger {
	private static string $request_id = '';

	private static int $sequence = 0;

	public const WC_LOG_FILENAME = 'woocommerce-gateway-stripe';

	public const LOG_CONTEXT = [
		'source'             => self::WC_LOG_FILENAME,
		'stripe_version'     => WC_STRIPE_VERSION,
		'stripe_api_version' => WC_Stripe_API::STRIPE_API_VERSION,
	];

	private const ALLOWED_LOG_URL_PARAMETERS = [
		'wc-ajax'    => [
			'checkout',
			'update_order_review',
			'wc_stripe_create_setup_intent',
			'wc_stripe_create_checkout_session',
			'wc_stripe_update_checkout_session',
			'wc_stripe_create_payment_intent',
			'wc_stripe_update_payment_intent',
			'wc_stripe_init_setup_intent',
			'wc_stripe_update_order_status',
			'wc_stripe_update_failed_order',
			'wc_stripe_confirm_change_payment',
			'wc_stripe_verify_intent',
			'wc_stripe_get_cart_details',
			'wc_stripe_get_shipping_options',
			'wc_stripe_normalize_address',
			'wc_stripe_update_shipping_method',
			'wc_stripe_add_to_cart',
			'wc_stripe_get_selected_product_data',
			'wc_stripe_clear_cart',
			'wc_stripe_log_errors',
			'wc_stripe_get_express_checkout_nonces',
		],
		'wc-api'     => [ 'wc_stripe' ],
		'rest_route' => [ '/wc/store/v1/checkout' ],
	];

	/**
	 * Log handler instance.
	 *
	 * @see https://developer.wordpress.org/reference/classes/wp_logger/
	 * @see https://developer.woocommerce.com/docs/best-practices/data-management/logging/#log-handlers
	 *
	 * @var WC_Logger
	 */
	public static $logger;

	// Logs have eight different severity levels:
	// - emergency
	// - alert
	// - critical
	// - error
	// - warning
	// - notice
	// - info
	// - debug

	/**
	 * Creates a log entry of type emergency.
	 *
	 * @since 9.7.0
	 *
	 * @param string $message Message to send to the log file.
	 * @param array $context Additional context to add to the log.
	 *
	 * @return void
	 */
	public static function emergency( $message, $context = [] ) {
		if ( empty( self::$logger ) ) {
			self::$logger = wc_get_logger();
		}

		self::$logger->emergency( self::format_message( $message ), array_merge( self::get_request_context(), $context, [ 'backtrace' => true ] ) );
	}

	/**
	 * Creates a log entry of type alert.
	 *
	 * @since 9.7.0
	 *
	 * @param string $message Message to send to the log file.
	 * @param array $context Additional context to add to the log.
	 *
	 * @return void
	 */
	public static function alert( $message, $context = [] ) {
		if ( empty( self::$logger ) ) {
			self::$logger = wc_get_logger();
		}

		self::$logger->alert( self::format_message( $message ), array_merge( self::get_request_context(), $context, [ 'backtrace' => true ] ) );
	}

	/**
	 * Creates a log entry of type critical.
	 *
	 * @since 9.7.0
	 *
	 * @param string $message Message to send to the log file.
	 * @param array $context Additional context to add to the log.
	 *
	 * @return void
	 */
	public static function critical( $message, $context = [] ) {
		if ( empty( self::$logger ) ) {
			self::$logger = wc_get_logger();
		}

		self::$logger->critical( self::format_message( $message ), array_merge( self::get_request_context(), $context, [ 'backtrace' => true ] ) );
	}

	/**
	 * Creates a log entry of type error.
	 *
	 * @since 4.0.0
	 *
	 * @param string $message Message to send to the log file.
	 * @param array $context Additional context to add to the log.
	 *
	 * @return void
	 */
	public static function error( $message, $context = [] ) {
		if ( empty( self::$logger ) ) {
			self::$logger = wc_get_logger();
		}

		self::$logger->error( self::format_message( $message ), array_merge( self::get_request_context(), $context, [ 'backtrace' => true ] ) );
	}

	/**
	 * Creates a log entry of type warning.
	 *
	 * @since 9.7.0
	 *
	 * @param string $message Message to send to the log file.
	 * @param array $context Additional context to add to the log.
	 *
	 * @return void
	 */
	public static function warning( $message, $context = [] ) {
		if ( ! self::can_log( 'warning' ) ) {
			return;
		}

		if ( empty( self::$logger ) ) {
			self::$logger = wc_get_logger();
		}

		self::$logger->warning( self::format_message( $message ), array_merge( self::get_request_context(), $context, [ 'backtrace' => true ] ) );
	}

	/**
	 * Creates a log entry of type notice.
	 *
	 * @since 9.7.0
	 *
	 * @param string $message Message to send to the log file.
	 * @param array $context Additional context to add to the log.
	 *
	 * @return void
	 */
	public static function notice( $message, $context = [] ) {
		if ( ! self::can_log( 'notice' ) ) {
			return;
		}

		if ( empty( self::$logger ) ) {
			self::$logger = wc_get_logger();
		}

		self::$logger->notice( self::format_message( $message ), array_merge( self::get_request_context(), $context ) );
	}

	/**
	 * Creates a log entry of type info.
	 *
	 * @since 9.7.0
	 *
	 * @param string $message Message to send to the log file.
	 * @param array $context Additional context to add to the log.
	 *
	 * @return void
	 */
	public static function info( $message, $context = [] ) {
		if ( ! self::can_log( 'info' ) ) {
			return;
		}

		if ( empty( self::$logger ) ) {
			self::$logger = wc_get_logger();
		}

		self::$logger->info( self::format_message( $message ), array_merge( self::get_request_context(), $context ) );
	}

	/**
	 * Creates a log entry of type debug.
	 *
	 * @since 4.0.0
	 *
	 * @param string $message Message to send to the log file.
	 * @param array $context Additional context to add to the log.
	 *
	 * @return void
	 */
	public static function debug( $message, $context = [] ) {
		if ( ! self::can_log( 'debug' ) ) {
			return;
		}

		if ( empty( self::$logger ) ) {
			self::$logger = wc_get_logger();
		}

		self::$logger->debug( self::format_message( $message ), array_merge( self::get_request_context(), $context ) );
	}

	/**
	 * Redacts customer data and credentials in normal plugin logs.
	 *
	 * @since x.x.x
	 *
	 * @param mixed $data The value to redact for logging.
	 * @return mixed
	 */
	public static function redact_sensitive_data( $data ) {
		return self::redact_data( $data, 0 );
	}

	/**
	 * Bounds recursion because extension-provided log data can contain cycles.
	 *
	 * @since x.x.x
	 *
	 * @param mixed $data The value to redact for logging.
	 * @param int   $depth Current nesting depth.
	 * @return mixed
	 */
	private static function redact_data( $data, int $depth ) {
		if ( $depth >= 20 ) {
			return '[REDACTED]';
		}

		// OAuth code/state values are handled by Connect; here they can be diagnostics.
		$sensitive_keys = [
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

		// Replaced in full, as a partial mask can still expose personal details.
		$personal_data_keys = [
			'billing_details',
			'billing',
			'shipping',
			'shipping_address_zip',
			'address',
			'name',
			'first_name',
			'last_name',
			'payer_name',
			'cardholder_name',
			'verified_name',
			'verified_email',
			'verified_phone',
			'verified_address',
			'email',
			'payer_email',
			'phone',
			'receipt_email',
			'tax_id',
			'dob',
			'cashtag',
			// Customer descriptions and search queries hold the name.
			'description',
			'query',
			'customer_name',
			'customer_email',
			'last4',
			'iban_last4',
			'dynamic_last4',
			'exp_month',
			'exp_year',
			'fingerprint',
			'ip_address',
		];

		// Logging can run before WordPress permits loading plugin translations.
		if ( did_action( 'after_setup_theme' ) ) {
			$personal_data_keys[] = __( 'customer_name', 'woocommerce-gateway-stripe' );
			$personal_data_keys[] = __( 'customer_email', 'woocommerce-gateway-stripe' );
		}

		if ( is_object( $data ) ) {
			// Inspect a copy without invoking serialization methods or mutating the object.
			$data = (array) $data;
		}

		if ( is_array( $data ) ) {
			// Handle arrays recursively
			$redacted = [];
			foreach ( $data as $key => $value ) {
				// PHP prefixes non-public object properties with a NUL-delimited scope.
				$field = is_string( $key ) ? preg_replace( '/^.*\x00/', '', $key ) : $key;
				// Request filters can supply card fields using Stripe's bracket notation.
				$is_card_detail = is_string( $field ) && preg_match( '/(?:^card|\[card\])\[(?:number|cvc)\]$/', $field );
				if ( ( in_array( $field, $personal_data_keys, true ) || $is_card_detail ) && ! empty( $value ) ) {
					$redacted[ $key ] = '[REDACTED]';
				} elseif ( in_array( $field, $sensitive_keys, true ) && is_string( $value ) && ! empty( $value ) ) {
					$redacted[ $key ] = self::redact_string( $value );
				} else {
					$redacted[ $key ] = self::redact_data( $value, $depth + 1 );
					// Scope these names to card data so unrelated numeric diagnostics remain useful.
					if ( is_array( $redacted[ $key ] ) && is_string( $field ) && preg_match( '/(?:^card|\[card\])$/', $field ) ) {
						foreach ( $redacted[ $key ] as $card_key => $card_value ) {
							$card_field = is_string( $card_key ) ? preg_replace( '/^.*\x00/', '', $card_key ) : $card_key;
							if ( in_array( $card_field, [ 'number', 'cvc' ], true ) && ! empty( $card_value ) ) {
								$redacted[ $key ][ $card_key ] = '[REDACTED]';
							}
						}
					}
				}
			}
			return $redacted;
		}

		if ( is_string( $data ) ) {
			// Encoded form keys can contain the same nested personal fields as array payloads.
			$data = preg_replace_callback(
				'/((?:^|[?&])([^=\s?&#]+)=)([^&#]*)/',
				function ( $matches ) use ( $personal_data_keys ) {
					$field = urldecode( $matches[2] );
					$parts = preg_split( '/[\[\]]/', $field, -1, PREG_SPLIT_NO_EMPTY );

					$is_personal    = is_array( $parts ) && array_intersect( $parts, $personal_data_keys );
					$is_card_detail = preg_match(
						'/(?:^card|\[card\])\[(?:number|cvc)\]$/',
						$field
					);

					if ( '' === $matches[3] || ( ! $is_personal && ! $is_card_detail ) ) {
						return $matches[0];
					}

					return $matches[1] . '[REDACTED]';
				},
				$data
			) ?? '[REDACTED]';

			foreach ( $sensitive_keys as $key ) {
				$data = preg_replace_callback(
					'/((?:^|[?&])' . preg_quote( $key, '/' ) . '=)([^&#]*)/i',
					function ( $matches ) {
						$value = $matches[2];
						if ( strlen( $value ) > 0 ) {
							return $matches[1] . self::redact_string( $value );
						}
						return $matches[0];
					},
					$data
				) ?? '[REDACTED]';
			}
		}

		return $data;
	}

	/**
	 * Keeps the existing credential fragments used to identify keys in logs.
	 *
	 * @since x.x.x
	 *
	 * @param string $string The string to redact.
	 * @return string
	 */
	private static function redact_string( $string ) {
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

	/**
	 * Whether we can log based on the plugin settings.
	 *
	 * @param string|null $log_level The log level to check. Can be one of 'warning', 'notice', 'info', 'debug'.
	 *
	 * @return boolean
	 */
	public static function can_log( ?string $log_level = null ): bool {
		if ( WC_Stripe_Helper::is_verbose_debug_mode_enabled() ) {
			return true;
		}

		$settings = WC_Stripe_Helper::get_stripe_settings();

		if ( is_array( $settings ) && 'yes' === ( $settings['logging'] ?? 'no' ) ) {
			return true;
		}

		// Return early if there are no listeners for the 'wc_stripe_logger_can_log' filter.
		// We only want to call get_caller() if there are listeners for the filter.
		if ( ! has_filter( 'wc_stripe_logger_can_log' ) ) {
			return false;
		}

		$caller = self::get_caller();

		$calling_class    = null;
		$calling_function = null;

		if ( is_array( $caller ) ) {
			$calling_class    = $caller['class'] ?? null;
			$calling_function = $caller['function'] ?? null;
		}

		/**
		 * Filter to determine if logging is allowed.
		 * Extreme care should be taken when implementing hooks against this filter,
		 * as it will be called many times per request when a filter is active.
		 *
		 * @param boolean     $can_log   Whether logging is allowed.
		 * @param string|null $log_level The log level to check. Can be one of 'warning', 'notice', 'info', 'debug'.
		 * @param string|null $calling_class The class that called the log method. May be null if the caller is a function.
		 * @param string|null $calling_function The function or method that called the WC_Stripe_Logger log method.
		 *
		 * @since 10.8.0
		 */
		$can_log = apply_filters( 'wc_stripe_logger_can_log', false, $log_level, $calling_class, $calling_function );

		if ( is_bool( $can_log ) ) {
			return $can_log;
		}

		return false;
	}

	/**
	 * Error payloads may omit the message.
	 *
	 * @param string|null $message Message to format for the log.
	 */
	private static function format_message( $message ): string {
		if ( '' === self::$request_id ) {
			self::$request_id = wp_generate_uuid4();
		}

		return sprintf( '%s-%04d %s', self::$request_id, ++self::$sequence, $message );
	}

	private static function get_request_context(): array {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitize_log_url() validates and escapes URL components.
		$request_uri = isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '';
		$uri_path    = '';

		if ( '' !== $request_uri && '/' === substr( $request_uri, 0, 1 ) && '//' !== substr( $request_uri, 0, 2 ) ) {
			$parsed_path = wp_parse_url( $request_uri, PHP_URL_PATH );
			if ( is_string( $parsed_path ) && '/' === substr( $parsed_path, 0, 1 ) && '//' !== substr( $parsed_path, 0, 2 ) ) {
				$uri_path = $parsed_path;
			}
		}

		$home_url    = home_url( '/' );
		$origin      = is_string( $home_url ) ? self::sanitize_log_url( $home_url, false ) : '';
		$current_url = '' !== $origin && '' !== $uri_path ? self::sanitize_log_url( $origin . $request_uri ) : '';
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitize_log_url() validates and escapes URL components.
		$referrer     = isset( $_SERVER['HTTP_REFERER'] ) && is_string( $_SERVER['HTTP_REFERER'] ) ? wp_unslash( $_SERVER['HTTP_REFERER'] ) : '';
		$referrer_url = '' !== $referrer ? self::sanitize_log_url( $referrer ) : '';

		return array_merge(
			self::LOG_CONTEXT,
			[
				'request_url'  => $current_url,
				'referrer_url' => $referrer_url,
			]
		);
	}

	private static function sanitize_log_url( string $url, bool $include_path = true ): string {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) || empty( $parts['scheme'] ) ) {
			return '';
		}

		$scheme = strtolower( $parts['scheme'] );
		if ( ! in_array( $scheme, [ 'http', 'https' ], true ) ) {
			return '';
		}

		$safe_url = $scheme . '://' . $parts['host'];
		if ( isset( $parts['port'] ) ) {
			$safe_url .= ':' . $parts['port'];
		}
		if ( $include_path && isset( $parts['path'] ) ) {
			$safe_url .= $parts['path'];
		}
		if ( $include_path && isset( $parts['query'] ) ) {
			parse_str( $parts['query'], $query_parameters );
			$safe_parameters = [];
			foreach ( self::ALLOWED_LOG_URL_PARAMETERS as $key => $allowed_values ) {
				if ( isset( $query_parameters[ $key ] ) && is_string( $query_parameters[ $key ] ) && in_array( $query_parameters[ $key ], $allowed_values, true ) ) {
					$safe_parameters[ $key ] = $query_parameters[ $key ];
				}
			}
			if ( ! empty( $safe_parameters ) ) {
				$safe_url = add_query_arg( $safe_parameters, $safe_url );
			}
		}

		// Rebuilding drops credentials and fragments, while only recognized route parameters survive.
		$safe_url = esc_url_raw( $safe_url, [ 'http', 'https' ] );
		return is_string( $safe_url ) ? $safe_url : '';
	}

	/**
	 * Get the caller from outside this class.
	 *
	 * @return array|null {
	 *     The calling code that is trying to log something. When not null, has the following properties:
	 *
	 *     @type string|null $class    The class that called the log method. May be null if the caller is a function.
	 *     @type string      $function The function that called the log method.
	 * }
	 *
	 * @since 10.8.0
	 */
	private static function get_caller(): ?array {
		// Ignore arguments and only look at the last few frames, as we only want the first caller outside of this class.
		// - Direct call to WC_Stripe_Logger::can_log() -> self::get_caller() - we only need 2 frames.
		// - Direct call to WC_Stripe_Logger::<log_type>() -> self::can_log() -> self::get_caller() - we need 3 frames.
		$trace = debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 4 );

		// Start looking at frame 1, as we know we were called from within this class.
		for ( $frame_index = 1; $frame_index < 4; $frame_index++ ) {
			$frame = $trace[ $frame_index ] ?? null;
			// Return early if the second frame is not an array or does not contain a class or function.
			if ( ! is_array( $frame ) || ( empty( $frame['class'] ) && empty( $frame['function'] ) ) ) {
				return null;
			}

			$calling_class = $frame['class'] ?? null;

			// If the current frame is from this class, move to the next frame.
			if ( self::class === $calling_class ) {
				continue;
			}

			// @phpstan-ignore nullCoalesce.offset (The 'function' key may be empty if called from outside a function.)
			$calling_function = $frame['function'] ?? null;

			// If we have a calling function, we have something usable. The calling class may be null.
			if ( ! empty( $calling_function ) ) {
				return [
					'class'    => $calling_class,
					'function' => $calling_function,
				];
			}
		}

		return null;
	}
}
