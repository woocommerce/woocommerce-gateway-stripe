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

	public const WC_LOG_FILENAME = 'woocommerce-gateway-stripe';

	public const LOG_CONTEXT = [
		'source'             => self::WC_LOG_FILENAME,
		'stripe_version'     => WC_STRIPE_VERSION,
		'stripe_api_version' => WC_Stripe_API::STRIPE_API_VERSION,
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

		self::$logger->emergency( $message, array_merge( self::LOG_CONTEXT, $context, [ 'backtrace' => true ] ) );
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

		self::$logger->alert( $message, array_merge( self::LOG_CONTEXT, $context, [ 'backtrace' => true ] ) );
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

		self::$logger->critical( $message, array_merge( self::LOG_CONTEXT, $context, [ 'backtrace' => true ] ) );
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

		self::$logger->error( $message, array_merge( self::LOG_CONTEXT, $context, [ 'backtrace' => true ] ) );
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

		self::$logger->warning( $message, array_merge( self::LOG_CONTEXT, $context, [ 'backtrace' => true ] ) );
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

		self::$logger->notice( $message, array_merge( self::LOG_CONTEXT, $context ) );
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

		self::$logger->info( $message, array_merge( self::LOG_CONTEXT, $context ) );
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

		self::$logger->debug( $message, array_merge( self::LOG_CONTEXT, $context ) );
	}

	/**
	 * Redacts customer data and credentials in normal plugin logs.
	 *
	 * @since x.x.x
	 *
	 * @param mixed $data The value to redact for logging.
	 * @param int   $depth Current nesting depth.
	 * @return mixed
	 */
	public static function redact_sensitive_data( $data, int $depth = 0 ) {
		// Log contexts can contain cyclic objects or arrays supplied by extensions.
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
			'verified_name',
			'verified_email',
			'verified_phone',
			'verified_address',
			'email',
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
					$redacted[ $key ] = self::redact_sensitive_data( $value, $depth + 1 );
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
