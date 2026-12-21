<?php
/**
 * Class WC_Stripe_Radar_Blocked_Renewals
 */

use Automattic\WooCommerce\Enums\OrderStatus;

defined( 'ABSPATH' ) || exit;

/**
 * Tracks subscriptions that a Stripe Radar-blocked renewal left on hold without a way for the customer to pay.
 *
 * From 10.7.0 until 11.4.0, when Radar blocked a renewal, WooCommerce Subscriptions first scheduled a retry and
 * held back the Customer Renewal Invoice in favour of it, and the gateway then cancelled that retry. The customer
 * was never asked to pay, or was told to wait for a retry that never ran, and the subscription stayed on hold. The
 * fix stops new cases, so the subscriptions already affected are flagged once (see
 * WC_Stripe_Radar_Blocked_Renewals_Scan) and listed for the merchant, who can share each renewal order's payment
 * link with its customer.
 *
 * @since x.x.x
 */
final class WC_Stripe_Radar_Blocked_Renewals {

	/**
	 * Subscription meta holding the ID of the renewal order whose customer still needs a link to pay.
	 *
	 * @var string
	 */
	public const RENEWAL_ORDER_META_KEY = '_wc_stripe_radar_blocked_renewal_order_id';

	/**
	 * Query var that limits the Subscriptions list table to flagged subscriptions.
	 *
	 * @var string
	 */
	public const LIST_TABLE_QUERY_VAR = 'wc_stripe_radar_blocked_renewals';

	/**
	 * Option set once the merchant dismisses the notice, or once no flagged subscription is left.
	 *
	 * @var string
	 */
	private const NOTICE_DISMISSED_OPTION = 'wc_stripe_radar_blocked_renewals_notice_dismissed';

	/**
	 * Emails that give the customer a link to pay a renewal order: the automatic Customer Renewal Invoice, and the
	 * "Order details" email that is the only one a merchant can send from a renewal order.
	 *
	 * The Customer Payment Retry email is left out on purpose: it has a pay link too, but it tells the customer an
	 * automatic retry is coming, so a customer who got it before a later retry was blocked still needs a follow-up.
	 *
	 * @var string[]
	 */
	private const PAYMENT_LINK_EMAIL_IDS = [ 'customer_renewal_invoice', 'customer_invoice' ];

	/**
	 * Note fragments that identify an affected renewal order, built once per instance.
	 *
	 * @var array{retry_cancelled: string[][], payment_link_sent: string[][]}|null
	 */
	private $note_patterns = null;

	/**
	 * Registers the hooks that keep the flags current and show flagged subscriptions in the list table.
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		add_action( 'woocommerce_email_sent', [ $this, 'clear_flag_after_payment_link_email' ], 10, 3 );
		add_action( 'woocommerce_subscription_status_updated', [ $this, 'clear_flag_when_no_longer_on_hold' ], 10, 2 );
		add_filter( 'woocommerce_shop_subscription_list_table_prepare_items_query_args', [ $this, 'filter_list_table_query_args' ] );
		add_filter( 'request', [ $this, 'filter_legacy_list_table_request' ] );
	}

	/**
	 * Flags the subscription when a Radar block left its latest renewal order without a payment link.
	 *
	 * @param mixed $subscription The subscription to check.
	 * @return bool Whether the subscription was flagged.
	 */
	public function maybe_flag_subscription( $subscription ): bool {
		$renewal_order = $this->get_renewal_order_without_payment_link( $subscription );
		if ( null === $renewal_order ) {
			return false;
		}

		$subscription->update_meta_data( self::RENEWAL_ORDER_META_KEY, $renewal_order->get_id() );
		$subscription->save_meta_data();

		return true;
	}

	/**
	 * Returns the renewal order a Radar block left without a payment link, or null when the subscription is not affected.
	 *
	 * The renewal order notes are the only record of the block. They were saved in the language active when the
	 * renewal ran, so they are matched in English and in the site language; a renewal processed by an admin using
	 * another language is not detected.
	 *
	 * @param mixed $subscription The subscription to check.
	 * @return WC_Order|null
	 */
	public function get_renewal_order_without_payment_link( $subscription ): ?WC_Order {
		if ( ! $subscription instanceof WC_Subscription || ! $subscription->has_status( 'on-hold' ) ) {
			return null;
		}

		// Every Stripe gateway ID starts with the card gateway's ID, e.g. stripe_sepa_debit.
		if ( 0 !== strpos( (string) $subscription->get_payment_method(), WC_Stripe_UPE_Payment_Gateway::ID ) ) {
			return null;
		}

		$renewal_order = $subscription->get_last_order( 'all', 'renewal' );
		if ( ! $renewal_order instanceof WC_Order || ! $renewal_order->has_status( [ OrderStatus::FAILED, OrderStatus::PENDING ] ) ) {
			return null;
		}

		if ( self::has_scheduled_retry( $renewal_order ) ) {
			return null;
		}

		$patterns       = $this->get_note_patterns();
		$retry_canceled = false;
		foreach ( wc_get_order_notes( [ 'order_id' => $renewal_order->get_id() ] ) as $note ) {
			$content = is_object( $note ) && isset( $note->content ) && is_string( $note->content ) ? $note->content : '';

			// Any payment link sent for this order, before or after the block, gave the customer a way to pay it.
			if ( self::matches_any_pattern( $content, $patterns['payment_link_sent'] ) ) {
				return null;
			}

			if ( self::matches_any_pattern( $content, $patterns['retry_cancelled'] ) ) {
				$retry_canceled = true;
			}
		}

		return $retry_canceled ? $renewal_order : null;
	}

	/**
	 * Counts the flagged subscriptions that are still on hold.
	 *
	 * @return int
	 */
	public static function count_flagged_subscriptions(): int {
		// The posts-storage order query ignores meta_query, so it would count every subscription on hold.
		if ( ! WC_Stripe_Woo_Compat_Utils::is_custom_orders_table_enabled() ) {
			$query = new WP_Query(
				[
					'post_type'      => 'shop_subscription',
					'post_status'    => 'wc-on-hold',
					'fields'         => 'ids',
					'posts_per_page' => 1,
					'meta_query'     => [ self::get_flag_meta_query() ], // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				]
			);

			return absint( $query->found_posts );
		}

		$result = wc_get_orders(
			[
				'type'       => 'shop_subscription',
				'status'     => [ 'wc-on-hold' ],
				'return'     => 'ids',
				'limit'      => 1,
				'paginate'   => true,
				'meta_query' => [ self::get_flag_meta_query() ], // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
			]
		);

		return is_object( $result ) && isset( $result->total ) ? absint( $result->total ) : 0;
	}

	/**
	 * Returns how many flagged subscriptions the notice should report, or 0 when it should not be shown.
	 *
	 * @return int
	 */
	public static function count_subscriptions_for_notice(): int {
		if ( 'yes' === get_option( self::NOTICE_DISMISSED_OPTION ) || ! WC_Stripe_Radar_Blocked_Renewals_Scan::is_complete() ) {
			return 0;
		}

		$count = self::count_flagged_subscriptions();

		// The scan runs once, so no subscription is flagged after this point: stop querying for good.
		if ( 0 === $count ) {
			self::dismiss_notice();
		}

		return $count;
	}

	/**
	 * Hides the notice for good.
	 *
	 * @return void
	 */
	public static function dismiss_notice(): void {
		update_option( self::NOTICE_DISMISSED_OPTION, 'yes', false );
	}

	/**
	 * Returns the Subscriptions list table URL filtered to flagged subscriptions.
	 *
	 * @return string
	 */
	public static function get_list_table_url(): string {
		$base_url = WC_Stripe_Woo_Compat_Utils::is_custom_orders_table_enabled()
			? admin_url( 'admin.php?page=wc-orders--shop_subscription' )
			: admin_url( 'edit.php?post_type=shop_subscription' );

		return add_query_arg( self::LIST_TABLE_QUERY_VAR, '1', $base_url );
	}

	/**
	 * Clears the flag once a payment link email is sent for the flagged renewal order, however it was sent.
	 *
	 * @param mixed $sent     Whether the email was sent.
	 * @param mixed $email_id The email ID.
	 * @param mixed $email    The email object.
	 * @return void
	 */
	public function clear_flag_after_payment_link_email( $sent, $email_id, $email ): void {
		if ( ! $sent || ! in_array( $email_id, self::PAYMENT_LINK_EMAIL_IDS, true ) || ! function_exists( 'wcs_get_subscriptions_for_renewal_order' ) ) {
			return;
		}

		$order = is_object( $email ) && isset( $email->object ) ? $email->object : null;
		if ( ! $order instanceof WC_Order ) {
			return;
		}

		foreach ( wcs_get_subscriptions_for_renewal_order( $order ) as $subscription ) {
			if ( $subscription instanceof WC_Subscription && absint( $subscription->get_meta( self::RENEWAL_ORDER_META_KEY ) ) === $order->get_id() ) {
				self::clear_flag( $subscription );
			}
		}
	}

	/**
	 * Clears the flag when the subscription leaves on-hold, so a later, unrelated hold does not list it again.
	 *
	 * @param mixed $subscription The subscription.
	 * @param mixed $new_status   The new status.
	 * @return void
	 */
	public function clear_flag_when_no_longer_on_hold( $subscription, $new_status ): void {
		if ( ! $subscription instanceof WC_Subscription || 'on-hold' === $new_status || '' === (string) $subscription->get_meta( self::RENEWAL_ORDER_META_KEY ) ) {
			return;
		}

		self::clear_flag( $subscription );
	}

	/**
	 * Limits the HPOS Subscriptions list table to flagged subscriptions when the query var is present.
	 *
	 * @param mixed $query_args The list table query args.
	 * @return mixed
	 */
	public function filter_list_table_query_args( $query_args ) {
		if ( ! is_array( $query_args ) || ! self::is_list_table_filter_requested() ) {
			return $query_args;
		}

		$query_args['status']       = [ 'wc-on-hold' ];
		$query_args['meta_query']   = isset( $query_args['meta_query'] ) && is_array( $query_args['meta_query'] ) ? $query_args['meta_query'] : []; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
		$query_args['meta_query'][] = self::get_flag_meta_query();

		return $query_args;
	}

	/**
	 * Limits the posts-storage Subscriptions list table to flagged subscriptions when the query var is present.
	 *
	 * @param mixed $query_vars The main query vars.
	 * @return mixed
	 */
	public function filter_legacy_list_table_request( $query_vars ) {
		global $typenow;

		if ( ! is_array( $query_vars ) || ! is_admin() || 'shop_subscription' !== $typenow || ! self::is_list_table_filter_requested() ) {
			return $query_vars;
		}

		$query_vars['post_status']  = 'wc-on-hold';
		$query_vars['meta_query']   = isset( $query_vars['meta_query'] ) && is_array( $query_vars['meta_query'] ) ? $query_vars['meta_query'] : []; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
		$query_vars['meta_query'][] = self::get_flag_meta_query();

		return $query_vars;
	}

	/**
	 * Removes the flag from the subscription.
	 *
	 * @param WC_Subscription $subscription The subscription.
	 * @return void
	 */
	private static function clear_flag( WC_Subscription $subscription ): void {
		$subscription->delete_meta_data( self::RENEWAL_ORDER_META_KEY );
		$subscription->save_meta_data();
	}

	/**
	 * Returns whether the current request asks for the flagged subscriptions only.
	 *
	 * @return bool
	 */
	private static function is_list_table_filter_requested(): bool {
		// Only narrows a read-only list, so no nonce is needed.
		return isset( $_GET[ self::LIST_TABLE_QUERY_VAR ] ) && '1' === $_GET[ self::LIST_TABLE_QUERY_VAR ]; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	}

	/**
	 * Returns the meta query clause matching flagged subscriptions.
	 *
	 * @return array{key: string, compare: string}
	 */
	private static function get_flag_meta_query(): array {
		return [
			'key'     => self::RENEWAL_ORDER_META_KEY,
			'compare' => 'EXISTS',
		];
	}

	/**
	 * Returns whether WooCommerce Subscriptions still has a retry scheduled or running for the order.
	 *
	 * @param WC_Order $order The renewal order.
	 * @return bool
	 */
	private static function has_scheduled_retry( WC_Order $order ): bool {
		if ( ! class_exists( 'WCS_Retry_Manager' ) ) {
			return false;
		}

		$retry = WCS_Retry_Manager::store()->get_last_retry_for_order( $order->get_id() );

		return is_object( $retry ) && method_exists( $retry, 'get_status' ) && in_array( $retry->get_status(), [ 'pending', 'processing' ], true );
	}

	/**
	 * Returns whether the note matches one of the patterns.
	 *
	 * @param string     $content  The note content.
	 * @param string[][] $patterns Patterns, each a list of fragments that must all appear in the note.
	 * @return bool
	 */
	private static function matches_any_pattern( string $content, array $patterns ): bool {
		foreach ( $patterns as $fragments ) {
			$matches = true;
			foreach ( $fragments as $fragment ) {
				if ( false === strpos( $content, $fragment ) ) {
					$matches = false;
					break;
				}
			}

			if ( $matches ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Returns the note patterns, in English and in the site language.
	 *
	 * Strings from other text domains are looked up there, because that is where the notes were translated.
	 *
	 * @return array{retry_cancelled: string[][], payment_link_sent: string[][]}
	 */
	private function get_note_patterns(): array {
		if ( null !== $this->note_patterns ) {
			return $this->note_patterns;
		}

		// The scan can run in an admin's request, whose language may differ from the one the notes were saved in.
		$switched_locale = function_exists( 'switch_to_locale' ) && switch_to_locale( get_locale() );

		$retry_cancelled = [
			'The automatic retry has been cancelled to prevent further blocked payment attempts.',
			__( 'The automatic retry has been cancelled to prevent further blocked payment attempts.', 'woocommerce-gateway-stripe' ),
		];

		$email_titles = [
			[ 'Customer Renewal Invoice', __( 'Customer Renewal Invoice', 'woocommerce-subscriptions' ) ], // phpcs:ignore WordPress.WP.I18n.TextDomainMismatch
			[ 'Order details', __( 'Order details', 'woocommerce' ) ], // phpcs:ignore WordPress.WP.I18n.TextDomainMismatch
			// The title of the "Order details" email when the block email editor is enabled.
			[ 'Payment request', __( 'Payment request', 'woocommerce' ) ], // phpcs:ignore WordPress.WP.I18n.TextDomainMismatch
		];

		$payment_link_sent = [
			// Notes WooCommerce adds when a merchant sends the "Order details" email from the order screen or REST API.
			'Order details manually sent to customer.',
			__( 'Order details manually sent to customer.', 'woocommerce' ), // phpcs:ignore WordPress.WP.I18n.TextDomainMismatch
			'Order details sent to %s.',
			/* translators: %s: email address. */
			__( 'Order details sent to %s.', 'woocommerce' ), // phpcs:ignore WordPress.WP.I18n.TextDomainMismatch
		];
		foreach ( $email_titles as $titles ) {
			// The note WooCommerce 10.9+ adds for every email it sends.
			$payment_link_sent[] = sprintf( 'Email "%s" sent.', $titles[0] );
			/* translators: %s: email title. */
			$payment_link_sent[] = sprintf( __( 'Email "%s" sent.', 'woocommerce' ), $titles[1] ); // phpcs:ignore WordPress.WP.I18n.TextDomainMismatch
		}

		if ( $switched_locale ) {
			restore_previous_locale();
		}

		$this->note_patterns = [
			'retry_cancelled'   => self::to_patterns( $retry_cancelled ),
			'payment_link_sent' => self::to_patterns( $payment_link_sent ),
		];

		return $this->note_patterns;
	}

	/**
	 * Splits each string on its placeholder into fragments that must all appear in a matching note.
	 *
	 * @param string[] $strings The note strings.
	 * @return string[][]
	 */
	private static function to_patterns( array $strings ): array {
		$patterns = [];
		foreach ( array_unique( $strings ) as $string ) {
			$fragments = array_values( array_filter( array_map( 'trim', explode( '%s', $string ) ) ) );
			if ( ! empty( $fragments ) ) {
				$patterns[] = $fragments;
			}
		}

		return $patterns;
	}
}
