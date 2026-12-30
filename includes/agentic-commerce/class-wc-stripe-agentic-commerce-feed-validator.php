<?php
/**
 * Feed Validator class for Stripe Agentic Commerce.
 *
 * @package WooCommerce_Stripe
 * @since 10.5.0
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Automattic\WooCommerce\Internal\ProductFeed\Feed\FeedValidatorInterface;

/**
 * Validates product feed entries for Stripe Agentic Commerce.
 *
 * Ensures product data meets Stripe's requirements and format specifications.
 *
 * @since 10.5.0
 */
class WC_Stripe_Agentic_Commerce_Feed_Validator implements FeedValidatorInterface {
	/**
	 * Variant attributes that must be consistent within an item group.
	 *
	 * Per Stripe spec, all variants in an item_group_id must use the same attribute set.
	 */
	private const VARIANT_ATTRIBUTES = [ 'color', 'size', 'material', 'gender', 'size_system' ];

	/**
	 * Cap on the number of failing products retained in detail by
	 * {@see self::$collected_errors}. Anything past the cap is counted in
	 * {@see self::$overflow_count} so the eventual log entry stays bounded
	 * regardless of catalog size.
	 */
	protected const MAX_COLLECTED_ERRORS = 50;

	/**
	 * Stripe feed schema definition.
	 *
	 * @var array
	 */
	protected array $schema;

	/**
	 * Tracks which variant attributes are used per item_group_id.
	 *
	 * Maps item_group_id => list of attribute names that are non-empty.
	 *
	 * @var array<string, string[]>
	 */
	protected array $variant_attribute_sets = [];

	/**
	 * Per-product validation failures accumulated during this validator's
	 * lifetime. Maps product_id => list of error messages. Capped at
	 * {@see self::MAX_COLLECTED_ERRORS}; subsequent failures bump
	 * {@see self::$overflow_count} instead.
	 *
	 * @var array<int, string[]>
	 */
	protected array $collected_errors = [];

	/**
	 * Number of additional products with validation failures beyond
	 * {@see self::MAX_COLLECTED_ERRORS} — used to expose a "+ N truncated"
	 * trailer to the caller without keeping the full payload.
	 *
	 * @var int
	 */
	protected int $overflow_count = 0;

	/**
	 * Products dropped by the visibility filter, not by validation. The caller
	 * subtracts this from the skip total so exclusions don't log as failures or
	 * trigger "Partial success".
	 *
	 * @since 10.8.0
	 * @var int
	 */
	protected int $excluded_count = 0;

	/**
	 * `delete=true` rows waved into the feed — entries, but not synced
	 * products, so the caller subtracts this from the entry count.
	 *
	 * @since x.x.x
	 * @var int
	 */
	protected int $removed_count = 0;

	/**
	 * Non-empty return from {@see self::validate_entry()} for an excluded product,
	 * so the walker drops the row without recording it as a validation error.
	 *
	 * @since 10.8.0
	 */
	private const EXCLUDED_SENTINEL = '__excluded_by_filter__';

	/**
	 * Initialize validator with schema.
	 *
	 * @since 10.5.0
	 */
	public function __construct() {
		$this->schema = WC_Stripe_Agentic_Commerce_Feed_Schema::get_schema();
	}

	/**
	 * Validate product feed entry.
	 *
	 * @since 10.5.0
	 * @param array       $row     Product data row to validate.
	 * @param \WC_Product $product Product object for context.
	 * @return array Array of validation error messages (empty if valid).
	 */
	public function validate_entry( array $row, \WC_Product $product ): array {
		// An excluded product arrives as an empty row (map_product()'s skip signal):
		// drop it as an exclusion, not a validation failure. The non-empty return
		// makes the walker skip add_entry; the empty-row guard keeps the filter
		// check off the normal path.
		if ( empty( $row ) && ! WC_Stripe_Agentic_Commerce_Product_Mapper::should_sync_product( $product ) ) {
			++$this->excluded_count;
			return [ self::EXCLUDED_SENTINEL ];
		}

		// Stripe reads only `id` and `delete` from a removal row, so the checks
		// below would wrongly reject its null-filled columns. A valid ID is enough.
		$is_removal = WC_Stripe_Agentic_Commerce_Product_Mapper::is_delete_row( $row );
		$id         = $row['id'] ?? null;
		if ( $is_removal && ( is_string( $id ) || is_int( $id ) ) && ( ! empty( $id ) || '0' === $id ) ) {
			++$this->removed_count;
			return [];
		}

		$errors = array_merge(
			// Validate required fields.
			$this->validate_required_fields( $row ),
			// Validate field formats.
			$this->validate_field_formats( $row ),
			// Validate business rules.
			$this->validate_business_rules( $row, $product ),
			// Validate variant attribute consistency across entries.
			$this->validate_variant_consistency( $row ),
		);

		// Complete catalog fields cannot make a malformed removal ID valid.
		if ( $is_removal ) {
			$errors[] = __( 'Invalid removal ID: expected a non-empty string or non-zero integer.', 'woocommerce-gateway-stripe' );
		}

		/**
		 * Filter validation errors.
		 *
		 * @since 10.5.0
		 * @param array       $errors  Validation error messages.
		 * @param array       $row     Product data row.
		 * @param \WC_Product $product Product object.
		 */
		$errors = apply_filters( 'wc_stripe_agentic_commerce_validation_errors', $errors, $row, $product );

		// Accumulate failing rows so the caller can emit a single rolled-up log
		// entry per sync rather than one line per product (which would bloat
		// logs on a catalog with systemic schema issues). Cap retained detail
		// at MAX_COLLECTED_ERRORS; everything past the cap is counted into
		// $overflow_count instead.
		if ( ! empty( $errors ) ) {
			if ( count( $this->collected_errors ) < self::MAX_COLLECTED_ERRORS ) {
				$this->collected_errors[ $product->get_id() ] = $errors;
			} else {
				++$this->overflow_count;
			}
		}

		return $errors;
	}

	/**
	 * Return the per-product validation failures accumulated by this
	 * validator. Intended for the caller (the integration) to log once at
	 * the end of a sync, rather than the validator logging per-row.
	 *
	 * @since 10.7.0
	 * @return array{products: array<int, string[]>, truncated: int}
	 */
	public function get_collected_errors(): array {
		return [
			'products'  => $this->collected_errors,
			'truncated' => $this->overflow_count,
		];
	}

	/**
	 * Count of products dropped by the visibility filter this run.
	 *
	 * @since 10.8.0
	 * @return int
	 */
	public function get_excluded_count(): int {
		return $this->excluded_count;
	}

	/**
	 * Count of `delete=true` removal rows admitted into the feed this run.
	 *
	 * @since x.x.x
	 * @return int
	 */
	public function get_removed_count(): int {
		return $this->removed_count;
	}

	/**
	 * Validate required fields are present.
	 *
	 * @since 10.5.0
	 * @param array $row Product data row.
	 * @return array Validation errors.
	 */
	protected function validate_required_fields( array $row ): array {
		$errors          = [];
		$required_fields = WC_Stripe_Agentic_Commerce_Feed_Schema::get_required_fields();

		foreach ( $required_fields as $field ) {
			if ( ! isset( $row[ $field ] ) || '' === $row[ $field ] ) {
				$errors[] = sprintf(
					/* translators: %s: field name */
					__( 'Required field "%s" is missing or empty.', 'woocommerce-gateway-stripe' ),
					$field
				);
			}
		}

		// Validate conditionally required fields.
		$errors = array_merge( $errors, $this->validate_conditional_requirements( $row ) );

		return $errors;
	}

	/**
	 * Validate conditionally required fields.
	 *
	 * @since 10.5.0
	 * @param array $row Product data row.
	 * @return array Validation errors.
	 */
	protected function validate_conditional_requirements( array $row ): array {
		$errors = [];

		// GTIN or MPN required (at least one must be present).
		if ( empty( $row['gtin'] ) && empty( $row['mpn'] ) ) {
			$errors[] = __( 'Either GTIN or MPN must be provided.', 'woocommerce-gateway-stripe' );
		}

		// Google Product Category or Product Category required (at least one).
		if ( empty( $row['google_product_category'] ) && empty( $row['product_category'] ) ) {
			$errors[] = __( 'Either google_product_category or product_category must be provided.', 'woocommerce-gateway-stripe' );
		}

		// Availability date required for preorder items.
		if ( isset( $row['availability'] ) && 'preorder' === $row['availability'] ) {
			if ( empty( $row['availability_date'] ) ) {
				$errors[] = __( 'availability_date is required when availability is "preorder".', 'woocommerce-gateway-stripe' );
			}
		}

		// Sale price effective date required when sale_price exists.
		if ( ! empty( $row['sale_price'] ) && empty( $row['sale_price_effective_date'] ) ) {
			$errors[] = __( 'sale_price_effective_date is required when sale_price is provided.', 'woocommerce-gateway-stripe' );
		}

		// Inventory quantity required when inventory is tracked.
		if ( isset( $row['inventory_not_tracked'] ) && 'false' === $row['inventory_not_tracked'] ) {
			if ( ! isset( $row['inventory_quantity'] ) ) {
				$errors[] = __( 'inventory_quantity is required when inventory_not_tracked is false.', 'woocommerce-gateway-stripe' );
			}
		}

		// Product review rating required when reviews exist.
		if ( isset( $row['product_review_count'] ) && (int) $row['product_review_count'] > 0 ) {
			if ( empty( $row['product_review_rating'] ) ) {
				$errors[] = __( 'product_review_rating is required when product_review_count > 0.', 'woocommerce-gateway-stripe' );
			}
		}

		return $errors;
	}

	/**
	 * Validate field formats.
	 *
	 * @since 10.5.0
	 * @param array $row Product data row.
	 * @return array Validation errors.
	 */
	protected function validate_field_formats( array $row ): array {
		$errors = [];

		// Validate Stripe tax code format.
		if ( ! empty( $row['stripe_product_tax_code'] ) ) {
			if ( ! preg_match( '/^txcd_\d{8}$/', $row['stripe_product_tax_code'] ) ) {
				$errors[] = sprintf(
					/* translators: %s: tax code value */
					__( 'Invalid stripe_product_tax_code format: "%s". Expected format: txcd_99999999', 'woocommerce-gateway-stripe' ),
					$row['stripe_product_tax_code']
				);
			}
		}

		// Validate price format.
		if ( ! empty( $row['price'] ) ) {
			if ( ! preg_match( '/^\d+\.\d{2}\s+[A-Z]{3}$/', $row['price'] ) ) {
				$errors[] = sprintf(
					/* translators: %s: price value */
					__( 'Invalid price format: "%s". Expected format: "15.00 USD"', 'woocommerce-gateway-stripe' ),
					$row['price']
				);
			}
		}

		// Validate sale price format.
		if ( ! empty( $row['sale_price'] ) ) {
			if ( ! preg_match( '/^\d+\.\d{2}\s+[A-Z]{3}$/', $row['sale_price'] ) ) {
				$errors[] = sprintf(
					/* translators: %s: sale price value */
					__( 'Invalid sale_price format: "%s". Expected format: "12.99 USD"', 'woocommerce-gateway-stripe' ),
					$row['sale_price']
				);
			}
		}

		// Validate availability enum.
		if ( ! empty( $row['availability'] ) ) {
			$valid_values = [ 'in_stock', 'out_of_stock', 'preorder', 'backorder' ];
			if ( ! in_array( $row['availability'], $valid_values, true ) ) {
				$errors[] = sprintf(
					/* translators: 1: availability value, 2: valid values list */
					__( 'Invalid availability value: "%1$s". Must be one of: %2$s', 'woocommerce-gateway-stripe' ),
					$row['availability'],
					implode( ', ', $valid_values )
				);
			}
		}

		// Validate tax behavior enum.
		if ( ! empty( $row['tax_behavior'] ) ) {
			$valid_values = [ 'inclusive', 'exclusive' ];
			if ( ! in_array( $row['tax_behavior'], $valid_values, true ) ) {
				$errors[] = sprintf(
					/* translators: 1: tax_behavior value, 2: valid values list */
					__( 'Invalid tax_behavior value: "%1$s". Must be one of: %2$s', 'woocommerce-gateway-stripe' ),
					$row['tax_behavior'],
					implode( ', ', $valid_values )
				);
			}
		}

		// Validate condition enum.
		if ( ! empty( $row['condition'] ) ) {
			$valid_values = [ 'new', 'refurbished', 'used' ];
			if ( ! in_array( $row['condition'], $valid_values, true ) ) {
				$errors[] = sprintf(
					/* translators: 1: condition value, 2: valid values list */
					__( 'Invalid condition value: "%1$s". Must be one of: %2$s', 'woocommerce-gateway-stripe' ),
					$row['condition'],
					implode( ', ', $valid_values )
				);
			}
		}

		// Validate gender enum.
		if ( ! empty( $row['gender'] ) ) {
			$valid_values = [ 'male', 'female', 'unisex' ];
			if ( ! in_array( $row['gender'], $valid_values, true ) ) {
				$errors[] = sprintf(
					/* translators: 1: gender value, 2: valid values list */
					__( 'Invalid gender value: "%1$s". Must be one of: %2$s', 'woocommerce-gateway-stripe' ),
					$row['gender'],
					implode( ', ', $valid_values )
				);
			}
		}

		// Validate age_group enum.
		if ( ! empty( $row['age_group'] ) ) {
			$valid_values = [ 'newborn', 'infant', 'toddler', 'kids', 'adult' ];
			if ( ! in_array( $row['age_group'], $valid_values, true ) ) {
				$errors[] = sprintf(
					/* translators: 1: age_group value, 2: valid values list */
					__( 'Invalid age_group value: "%1$s". Must be one of: %2$s', 'woocommerce-gateway-stripe' ),
					$row['age_group'],
					implode( ', ', $valid_values )
				);
			}
		}

		// Validate shipping_cost_basis enum.
		if ( ! empty( $row['shipping_cost_basis'] ) ) {
			$valid_values = [ 'per_order', 'per_item' ];
			if ( ! in_array( $row['shipping_cost_basis'], $valid_values, true ) ) {
				$errors[] = sprintf(
					/* translators: 1: shipping_cost_basis value, 2: valid values list */
					__( 'Invalid shipping_cost_basis value: "%1$s". Must be one of: %2$s', 'woocommerce-gateway-stripe' ),
					$row['shipping_cost_basis'],
					implode( ', ', $valid_values )
				);
			}
		}

		return $errors;
	}

	/**
	 * Validate business rules.
	 *
	 * @since 10.5.0
	 * @param array       $row     Product data row.
	 * @param \WC_Product $product Product object.
	 * @return array Validation errors.
	 */
	protected function validate_business_rules( array $row, \WC_Product $product ): array {
		$errors = [];

		// Validate sale price is less than regular price.
		if ( ! empty( $row['sale_price'] ) && ! empty( $row['price'] ) ) {
			$sale_price    = (float) preg_replace( '/[^\d.]/', '', $row['sale_price'] );
			$regular_price = (float) preg_replace( '/[^\d.]/', '', $row['price'] );

			if ( $sale_price >= $regular_price ) {
				$errors[] = sprintf(
					/* translators: 1: sale price, 2: regular price */
					__( 'Sale price (%1$s) must be less than regular price (%2$s).', 'woocommerce-gateway-stripe' ),
					$row['sale_price'],
					$row['price']
				);
			}
		}

		// Validate inventory quantity is non-negative.
		if ( isset( $row['inventory_quantity'] ) ) {
			if ( (int) $row['inventory_quantity'] < 0 ) {
				$errors[] = sprintf(
					/* translators: %d: inventory quantity */
					__( 'inventory_quantity must be non-negative, got: %d', 'woocommerce-gateway-stripe' ),
					$row['inventory_quantity']
				);
			}
		}

		// Validate product review rating is in range 1-5.
		if ( ! empty( $row['product_review_rating'] ) ) {
			$rating = (float) $row['product_review_rating'];
			if ( $rating < 1 || $rating > 5 ) {
				$errors[] = sprintf(
					/* translators: %s: rating value */
					__( 'product_review_rating must be between 1 and 5, got: %s', 'woocommerce-gateway-stripe' ),
					$row['product_review_rating']
				);
			}
		}

		// Validate return rate is percentage (0-100).
		if ( ! empty( $row['return_rate'] ) ) {
			$return_rate = (float) $row['return_rate'];
			if ( $return_rate < 0 || $return_rate > 100 ) {
				$errors[] = sprintf(
					/* translators: %s: return rate value */
					__( 'return_rate must be between 0 and 100, got: %s', 'woocommerce-gateway-stripe' ),
					$row['return_rate']
				);
			}
		}

		// Validate popularity score is in range 0-5.
		if ( ! empty( $row['popularity_score'] ) ) {
			$score = (float) $row['popularity_score'];
			if ( $score < 0 || $score > 5 ) {
				$errors[] = sprintf(
					/* translators: %s: popularity score value */
					__( 'popularity_score must be between 0 and 5, got: %s', 'woocommerce-gateway-stripe' ),
					$row['popularity_score']
				);
			}
		}

		return $errors;
	}

	/**
	 * Validate variant attribute consistency within item groups.
	 *
	 * Per Stripe spec, all variants sharing an item_group_id must use
	 * the same set of variant-distinguishing attributes.
	 *
	 * @since 10.5.0
	 * @param array $row Product data row.
	 * @return array Validation errors.
	 */
	protected function validate_variant_consistency( array $row ): array {
		if ( empty( $row['item_group_id'] ) ) {
			return [];
		}

		$group_id = $row['item_group_id'];

		// Determine which variant attributes are present (non-empty) in this row.
		$present_attributes = [];
		foreach ( self::VARIANT_ATTRIBUTES as $attr ) {
			if ( ! empty( $row[ $attr ] ) ) {
				$present_attributes[] = $attr;
			}
		}

		// First variant in group: record its attribute set.
		if ( ! isset( $this->variant_attribute_sets[ $group_id ] ) ) {
			$this->variant_attribute_sets[ $group_id ] = $present_attributes;
			return [];
		}

		// Subsequent variants: compare against the recorded set.
		$expected = $this->variant_attribute_sets[ $group_id ];

		if ( $present_attributes !== $expected ) {
			$expected_str = empty( $expected ) ? 'none' : implode( ', ', $expected );
			$actual_str   = empty( $present_attributes ) ? 'none' : implode( ', ', $present_attributes );

			return [
				sprintf(
					/* translators: 1: item group ID, 2: expected attributes, 3: actual attributes */
					__( 'Variant attribute mismatch in item_group_id "%1$s": expected attributes [%2$s], got [%3$s]. All variants in a group must use the same attribute set.', 'woocommerce-gateway-stripe' ),
					$group_id,
					$expected_str,
					$actual_str
				),
			];
		}

		return [];
	}
}
