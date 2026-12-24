<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

use Automattic\WooCommerce\Admin\Notes\Note;
use Automattic\WooCommerce\Admin\Notes\Notes;
use Automattic\WooCommerce\Admin\Notes\WC_Admin_Note;
use Automattic\WooCommerce\Admin\Notes\WC_Admin_Notes;
use Automattic\WooCommerce\Utilities\OrderUtil;

/**
 * Util class for handling compatibilities with different versions of WooCommerce core.
 */
class WC_Stripe_Woo_Compat_Utils {
	/**
	 * Return non-deprecated class for instantiating WC-Admin notes.
	 *
	 * @return string
	 */
	public static function get_note_class() {
		if ( class_exists( 'Automattic\WooCommerce\Admin\Notes\Note' ) ) {
			return Note::class;
		}

		return WC_Admin_Note::class;
	}

	/**
	 * Return non-deprecated class for instantiating WC-Admin notes.
	 *
	 * @return string
	 */
	public static function get_notes_class() {
		if ( class_exists( 'Automattic\WooCommerce\Admin\Notes\Notes' ) ) {
			return Notes::class;
		}

		return WC_Admin_Notes::class;
	}

	/**
	 * Checks if the custom orders table is enabled.
	 *
	 * @return bool Whether the custom orders table is enabled.
	 */
	public static function is_custom_orders_table_enabled() {
		return class_exists( 'Automattic\WooCommerce\Utilities\OrderUtil' ) && OrderUtil::custom_orders_table_usage_is_enabled();
	}

	/**
	 * Gets the order that the current screen is about.
	 *
	 * Uses the global order when WooCommerce has set it. Otherwise falls back to the global post,
	 * which holds the order when orders are stored as posts.
	 *
	 * @since x.x.x
	 *
	 * @return WC_Order|null The order, or null if the globals do not hold one.
	 */
	public static function get_current_order(): ?WC_Order {
		global $theorder, $post;

		if ( $theorder instanceof WC_Order ) {
			return $theorder;
		}

		// On most pages the global post is not an order. Looking it up anyway would query the orders table for nothing.
		if ( ! $post instanceof WP_Post || ! in_array( $post->post_type, wc_get_order_types(), true ) ) {
			return null;
		}

		$order = wc_get_order( $post->ID );

		return $order instanceof WC_Order ? $order : null;
	}
}
