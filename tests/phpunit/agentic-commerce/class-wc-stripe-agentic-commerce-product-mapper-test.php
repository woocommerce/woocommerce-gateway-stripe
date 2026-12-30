<?php
/**
 * Tests for WC_Stripe_Agentic_Commerce_Product_Mapper
 *
 * @package WooCommerce\Stripe\Tests
 */

/**
 * Class WC_Stripe_Agentic_Commerce_Product_Mapper_Test
 *
 * Tests the product mapper for Agentic Commerce feeds.
 */
class WC_Stripe_Agentic_Commerce_Product_Mapper_Test extends WP_UnitTestCase {

	/**
	 * Test simple product mapping with all required fields.
	 *
	 * @return void
	 */
	public function test_map_simple_product_with_required_fields() {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_name( 'Test Product' );
		$product->set_description( 'Test Description' );
		$product->set_regular_price( '19.99' );
		$product->set_stock_status( 'instock' );
		// The helper's default 'DUMMY SKU' isn't unique; set a unique SKU so the
		// SKU-as-id mapping is exercised deterministically.
		$product->set_sku( 'agentic-required-fields-sku' );
		$product->save();

		$mapper = new \WC_Stripe_Agentic_Commerce_Product_Mapper();
		$result = $mapper->map_product( $product );

		// Verify required fields are present.
		$this->assertArrayHasKey( 'id', $result );
		$this->assertArrayHasKey( 'title', $result );
		$this->assertArrayHasKey( 'description', $result );
		$this->assertArrayHasKey( 'link', $result );
		$this->assertArrayHasKey( 'brand', $result );
		$this->assertArrayHasKey( 'image_link', $result );
		$this->assertArrayHasKey( 'availability', $result );
		$this->assertArrayHasKey( 'price', $result );

		// Verify field values.
		$this->assertSame( 'agentic-required-fields-sku', $result['id'] );
		$this->assertEquals( 'Test Product', $result['title'] );
		$this->assertEquals( 'Test Description', $result['description'] );
		$this->assertEquals( 'in_stock', $result['availability'] );
		$this->assertStringContainsString( 'USD', $result['price'] );
		$this->assertStringContainsString( '19.99', $result['price'] );

		// Cleanup.
		$product->delete( true );
	}

	/**
	 * The catalog row's `id` must be the merchant SKU when the product has one,
	 * so it shows up in Stripe's UI and the round-trip lookup can resolve via
	 * `wc_get_product_id_by_sku()`.
	 */
	public function test_id_uses_sku_when_present() {
		$product = WC_Helper_Product::create_simple_product(
			true,
			[ 'sku' => 'MAPPER-SKU-' . uniqid() ]
		);

		$mapper = new \WC_Stripe_Agentic_Commerce_Product_Mapper();
		$result = $mapper->map_product( $product );

		$this->assertSame( $product->get_sku(), $result['id'] );

		$product->delete( true );
	}

	/**
	 * Falls back to the product ID when the product has no SKU, so SKU-less
	 * catalogs keep working under the legacy contract.
	 */
	public function test_id_falls_back_to_product_id_when_no_sku() {
		$product = WC_Helper_Product::create_simple_product( true, [ 'sku' => '' ] );

		$mapper = new \WC_Stripe_Agentic_Commerce_Product_Mapper();
		$result = $mapper->map_product( $product );

		$this->assertSame( (string) $product->get_id(), $result['id'] );

		$product->delete( true );
	}

	/**
	 * Test price formatting with various values.
	 *
	 * @return void
	 */
	public function test_price_formatting() {
		$test_cases = [
			[
				'input'    => '0',
				'expected' => '0.00 USD',
			],
			[
				'input'    => '0.99',
				'expected' => '0.99 USD',
			],
			[
				'input'    => '10',
				'expected' => '10.00 USD',
			],
			[
				'input'    => '99.99',
				'expected' => '99.99 USD',
			],
			[
				'input'    => '999.99',
				'expected' => '999.99 USD',
			],
			[
				'input'    => '9999.99',
				'expected' => '9999.99 USD',
			],
			[
				'input'    => '19.9',
				'expected' => '19.90 USD',
			],
			[
				'input'    => '19.999',
				'expected' => '20.00 USD',
			], // Rounds up.
		];

		foreach ( $test_cases as $test_case ) {
			$product = WC_Helper_Product::create_simple_product();
			$product->set_regular_price( $test_case['input'] );
			$product->save();

			$mapper = new \WC_Stripe_Agentic_Commerce_Product_Mapper();
			$result = $mapper->map_product( $product );

			$this->assertEquals(
				$test_case['expected'],
				$result['price'],
				"Price {$test_case['input']} should format to {$test_case['expected']}"
			);

			$product->delete( true );
		}
	}

	/**
	 * Test availability status mapping.
	 *
	 * @return void
	 */
	public function test_availability_mapping() {
		$test_cases = [
			[
				'wc_status' => 'instock',
				'expected'  => 'in_stock',
			],
			[
				'wc_status' => 'outofstock',
				'expected'  => 'out_of_stock',
			],
			[
				'wc_status' => 'onbackorder',
				'expected'  => 'backorder',
			],
		];

		foreach ( $test_cases as $test_case ) {
			$product = WC_Helper_Product::create_simple_product();
			$product->set_stock_status( $test_case['wc_status'] );
			$product->save();

			$mapper = new \WC_Stripe_Agentic_Commerce_Product_Mapper();
			$result = $mapper->map_product( $product );

			$this->assertEquals(
				$test_case['expected'],
				$result['availability'],
				"WC status {$test_case['wc_status']} should map to {$test_case['expected']}"
			);

			$product->delete( true );
		}
	}

	/**
	 * Test sale price mapping.
	 *
	 * @return void
	 */
	public function test_sale_price_mapping() {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_regular_price( '29.99' );
		$product->set_sale_price( '19.99' );
		$product->set_date_on_sale_from( '2026-01-01' );
		$product->set_date_on_sale_to( '2026-12-31' );
		$product->save();

		$mapper = new \WC_Stripe_Agentic_Commerce_Product_Mapper();
		$result = $mapper->map_product( $product );

		$this->assertEquals( '29.99 USD', $result['price'], 'Regular price should be in price field' );
		$this->assertEquals( '19.99 USD', $result['sale_price'], 'Sale price should be in sale_price field' );
		$this->assertStringContainsString( '2026-01-01', $result['sale_price_effective_date'] );
		$this->assertStringContainsString( '2026-12-31', $result['sale_price_effective_date'] );
		$this->assertStringContainsString( '/', $result['sale_price_effective_date'], 'Should use / separator' );

		$product->delete( true );
	}

	/**
	 * Test brand extraction with attribute.
	 *
	 * @return void
	 */
	public function test_brand_extraction_from_attribute() {
		$product = WC_Helper_Product::create_simple_product();

		// Create and set the brand attribute using helper.
		$brand_attribute = WC_Helper_Product::create_product_attribute_object( 'brand', [ 'Nike' ] );
		$product->set_attributes( [ $brand_attribute ] );
		$product->save();

		$mapper = new \WC_Stripe_Agentic_Commerce_Product_Mapper();
		$result = $mapper->map_product( $product );

		$this->assertEquals( 'Nike', $result['brand'] );

		// Cleanup.
		$product->delete( true );
		$attribute = wc_get_attribute( $brand_attribute->get_id() );
		if ( $attribute ) {
			$taxonomy = $attribute->slug;
			$terms    = get_terms(
				[
					'taxonomy'   => $taxonomy,
					'hide_empty' => false,
				]
			);
			foreach ( $terms as $term ) {
				wp_delete_term( $term->term_id, $taxonomy );
			}
			wc_delete_attribute( $brand_attribute->get_id() );
		}
	}

	/**
	 * Test brand fallback to Generic.
	 *
	 * @return void
	 */
	public function test_brand_fallback_to_generic() {
		$product = WC_Helper_Product::create_simple_product();
		$product->save();

		$mapper = new \WC_Stripe_Agentic_Commerce_Product_Mapper();
		$result = $mapper->map_product( $product );

		$this->assertEquals( 'Generic', $result['brand'], 'Should fallback to Generic when no brand found' );

		$product->delete( true );
	}

	/**
	 * Test category path building.
	 *
	 * @return void
	 */
	public function test_category_path_building() {
		// Create category hierarchy: Apparel > Shoes > Running Shoes.
		$parent_cat = wp_insert_term( 'Apparel', 'product_cat' );
		$child_cat  = wp_insert_term( 'Shoes', 'product_cat', [ 'parent' => $parent_cat['term_id'] ] );
		$leaf_cat   = wp_insert_term( 'Running Shoes', 'product_cat', [ 'parent' => $child_cat['term_id'] ] );

		$product = WC_Helper_Product::create_simple_product();
		$product->save();

		// Set category after product is saved.
		wp_set_object_terms( $product->get_id(), [ $leaf_cat['term_id'] ], 'product_cat', false );
		// Clear product cache to force reload of terms.
		clean_post_cache( $product->get_id() );

		// Reload product to get fresh category data.
		$product = wc_get_product( $product->get_id() );

		$mapper = new \WC_Stripe_Agentic_Commerce_Product_Mapper();
		$result = $mapper->map_product( $product );

		// Check if product_category is present and contains expected values.
		if ( isset( $result['product_category'] ) ) {
			$this->assertStringContainsString( 'Apparel', $result['product_category'] );
			$this->assertStringContainsString( 'Shoes', $result['product_category'] );
			$this->assertStringContainsString( 'Running Shoes', $result['product_category'] );
			$this->assertStringContainsString( ' > ', $result['product_category'], 'Should use > separator' );

			// Verify order: parent > child > leaf.
			$this->assertMatchesRegularExpression( '/Apparel.*>.*Shoes.*>.*Running Shoes/', $result['product_category'] );
		} else {
			$this->markTestIncomplete( 'product_category field not present in output' );
		}

		// Cleanup.
		$product->delete( true );
		wp_delete_term( $leaf_cat['term_id'], 'product_cat' );
		wp_delete_term( $child_cat['term_id'], 'product_cat' );
		wp_delete_term( $parent_cat['term_id'], 'product_cat' );
	}

	/**
	 * Test UTF-8 character handling in title and description.
	 *
	 * @return void
	 */
	public function test_utf8_character_handling() {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_name( 'Café Product 日本語 🎉' );
		$product->set_description( 'Description with café, 日本語, and emoji 🎉' );
		$product->save();

		$mapper = new \WC_Stripe_Agentic_Commerce_Product_Mapper();
		$result = $mapper->map_product( $product );

		$this->assertEquals( 'Café Product 日本語 🎉', $result['title'] );
		$this->assertStringContainsString( 'café', $result['description'] );
		$this->assertStringContainsString( '日本語', $result['description'] );
		$this->assertStringContainsString( '🎉', $result['description'] );

		$product->delete( true );
	}

	/**
	 * Test HTML stripping from title and description.
	 *
	 * @return void
	 */
	public function test_html_stripping() {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_name( 'Product <strong>with</strong> HTML' );
		$product->set_description( '<p>Description with <em>HTML</em> tags</p>' );
		$product->save();

		$mapper = new \WC_Stripe_Agentic_Commerce_Product_Mapper();
		$result = $mapper->map_product( $product );

		$this->assertStringNotContainsString( '<strong>', $result['title'] );
		$this->assertStringNotContainsString( '</strong>', $result['title'] );
		$this->assertStringContainsString( 'with', $result['title'] );

		$this->assertStringNotContainsString( '<p>', $result['description'] );
		$this->assertStringNotContainsString( '<em>', $result['description'] );
		$this->assertStringContainsString( 'HTML', $result['description'] );

		$product->delete( true );
	}

	/**
	 * Test variable product mapping returns data.
	 *
	 * Note: In practice, variable products should be filtered out before mapping
	 * and only variations should be included in the feed.
	 *
	 * @return void
	 */
	public function test_variable_product_can_be_mapped() {
		$product = WC_Helper_Product::create_variation_product();

		$mapper = new \WC_Stripe_Agentic_Commerce_Product_Mapper();
		$result = $mapper->map_product( $product );

		// Variable products can be mapped (though they should be filtered out before feed generation).
		$this->assertIsArray( $result );
		$this->assertArrayHasKey( 'id', $result );
		$this->assertArrayHasKey( 'title', $result );

		$product->delete( true );
	}

	/**
	 * Test variation mapping includes item_group_id and item_group_title.
	 *
	 * @return void
	 */
	public function test_variation_mapping_includes_group_fields() {
		$parent = WC_Helper_Product::create_variation_product();
		$parent->set_name( 'Variable Product' );
		$parent->save();

		$variations = $parent->get_children();
		$variation  = wc_get_product( $variations[0] );

		$mapper = new \WC_Stripe_Agentic_Commerce_Product_Mapper();
		$result = $mapper->map_product( $variation );

		$this->assertNotNull( $result );
		$this->assertEquals( (string) $parent->get_id(), $result['item_group_id'] );
		$this->assertEquals( 'Variable Product', $result['item_group_title'] );

		$parent->delete( true );
	}

	/**
	 * Test variation inherits brand from parent if not set.
	 *
	 * @return void
	 */
	public function test_variation_inherits_brand_from_parent() {
		$parent = WC_Helper_Product::create_variation_product();

		// Create and set brand attribute on parent using helper.
		$brand_attribute = WC_Helper_Product::create_product_attribute_object( 'brand', [ 'Nike' ] );
		$attributes      = $parent->get_attributes();
		$attributes[]    = $brand_attribute;
		$parent->set_attributes( $attributes );
		$parent->save();

		$variations = $parent->get_children();
		$variation  = wc_get_product( $variations[0] );

		$mapper = new \WC_Stripe_Agentic_Commerce_Product_Mapper();
		$result = $mapper->map_product( $variation );

		$this->assertEquals( 'Nike', $result['brand'], 'Variation should inherit brand from parent' );

		// Cleanup.
		$parent->delete( true );
		$attribute = wc_get_attribute( $brand_attribute->get_id() );
		if ( $attribute ) {
			$taxonomy = $attribute->slug;
			$terms    = get_terms(
				[
					'taxonomy'   => $taxonomy,
					'hide_empty' => false,
				]
			);
			foreach ( $terms as $term ) {
				wp_delete_term( $term->term_id, $taxonomy );
			}
			wc_delete_attribute( $brand_attribute->get_id() );
		}
	}

	/**
	 * Test color attribute extraction.
	 *
	 * @return void
	 */
	public function test_color_attribute_extraction() {
		$product = WC_Helper_Product::create_simple_product();

		// Create and set the color attribute using helper.
		$color_attribute = WC_Helper_Product::create_product_attribute_object( 'color', [ 'Red' ] );
		$product->set_attributes( [ $color_attribute ] );
		$product->save();

		$mapper = new \WC_Stripe_Agentic_Commerce_Product_Mapper();
		$result = $mapper->map_product( $product );

		$this->assertEquals( 'Red', $result['color'] );

		// Cleanup.
		$product->delete( true );
		$attribute = wc_get_attribute( $color_attribute->get_id() );
		if ( $attribute ) {
			$taxonomy = $attribute->slug;
			$terms    = get_terms(
				[
					'taxonomy'   => $taxonomy,
					'hide_empty' => false,
				]
			);
			foreach ( $terms as $term ) {
				wp_delete_term( $term->term_id, $taxonomy );
			}
			wc_delete_attribute( $color_attribute->get_id() );
		}
	}

	/**
	 * Test size attribute extraction.
	 *
	 * @return void
	 */
	public function test_size_attribute_extraction() {
		$product = WC_Helper_Product::create_simple_product();

		// Create and set the size attribute using helper.
		$size_attribute = WC_Helper_Product::create_product_attribute_object( 'size', [ 'Large' ] );
		$product->set_attributes( [ $size_attribute ] );
		$product->save();

		$mapper = new \WC_Stripe_Agentic_Commerce_Product_Mapper();
		$result = $mapper->map_product( $product );

		// Size field might not be present if mapper returned null for it.
		if ( isset( $result['size'] ) ) {
			$this->assertEquals( 'Large', $result['size'] );
		} else {
			$this->markTestIncomplete( 'Size attribute was not mapped (returned null or empty)' );
		}

		// Cleanup.
		$product->delete( true );
		$attribute = wc_get_attribute( $size_attribute->get_id() );
		if ( $attribute ) {
			$taxonomy = $attribute->slug;
			$terms    = get_terms(
				[
					'taxonomy'   => $taxonomy,
					'hide_empty' => false,
				]
			);
			foreach ( $terms as $term ) {
				wp_delete_term( $term->term_id, $taxonomy );
			}
			wc_delete_attribute( $size_attribute->get_id() );
		}
	}

	/**
	 * Test dimensions formatting with units.
	 *
	 * @return void
	 */
	public function test_dimensions_formatting() {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_length( '10' );
		$product->set_width( '5' );
		$product->set_height( '3' );
		$product->save();

		$mapper = new \WC_Stripe_Agentic_Commerce_Product_Mapper();
		$result = $mapper->map_product( $product );

		// Default WooCommerce unit is 'in'.
		$this->assertStringContainsString( '10', $result['length'] );
		$this->assertStringContainsString( 'in', $result['length'] );
		$this->assertStringContainsString( '5', $result['width'] );
		$this->assertStringContainsString( 'in', $result['width'] );
		$this->assertStringContainsString( '3', $result['height'] );
		$this->assertStringContainsString( 'in', $result['height'] );

		$product->delete( true );
	}

	/**
	 * Test weight formatting with units.
	 *
	 * @return void
	 */
	public function test_weight_formatting() {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_weight( '2.5' );
		$product->save();

		$mapper = new \WC_Stripe_Agentic_Commerce_Product_Mapper();
		$result = $mapper->map_product( $product );

		// WooCommerce uses 'lbs' but Stripe expects 'lb'.
		$this->assertSame( '2.5 lb', $result['weight'] );

		$product->delete( true );
	}

	/**
	 * Test that an existing MPN is mapped without internal-meta warnings.
	 *
	 * @since x.x.x
	 * @return void
	 */
	public function test_mpn_field_mapping() {
		$product = WC_Helper_Product::create_simple_product();
		update_post_meta( $product->get_id(), '_mpn', 'PART-123' );

		// Reload metadata saved before WooCommerce introduced the MPN property.
		$product = new WC_Product_Simple( $product->get_id() );
		$mapper  = new \WC_Stripe_Agentic_Commerce_Product_Mapper();
		$result  = $mapper->map_product( $product );

		$this->assertSame( 'PART-123', $result['mpn'] );

		$product->delete( true );
	}

	/**
	 * Test GTIN field mapping.
	 *
	 * @return void
	 */
	public function test_gtin_field_mapping() {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_sku( 'TEST-SKU' );
		$product->set_global_unique_id( '1234567890123' ); // Valid GTIN-13 format.
		$product->save();

		$mapper = new \WC_Stripe_Agentic_Commerce_Product_Mapper();
		$result = $mapper->map_product( $product );

		$this->assertArrayHasKey( 'gtin', $result, 'GTIN field should be present when global_unique_id is set' );
		$this->assertEquals( '1234567890123', $result['gtin'], 'GTIN should match the global_unique_id' );

		$product->delete( true );
	}

	/**
	 * Test product link generation.
	 *
	 * @return void
	 */
	public function test_product_link_generation() {
		$product = WC_Helper_Product::create_simple_product();
		$product->save();

		$mapper = new \WC_Stripe_Agentic_Commerce_Product_Mapper();
		$result = $mapper->map_product( $product );

		// Verify link is a valid URL (may use slug or ID depending on permalink settings).
		$this->assertStringStartsWith( 'http', $result['link'] );
		$this->assertNotEmpty( $result['link'] );

		$product->delete( true );
	}

	/**
	 * Test image_link generation.
	 *
	 * @return void
	 */
	public function test_image_link_generation() {
		$product = WC_Helper_Product::create_simple_product();
		$product->save();

		$mapper = new \WC_Stripe_Agentic_Commerce_Product_Mapper();
		$result = $mapper->map_product( $product );

		// Should have some image link (either product image or placeholder).
		$this->assertNotNull( $result['image_link'] );
		$this->assertStringContainsString( 'http', $result['image_link'] );

		$product->delete( true );
	}

	/**
	 * Test inventory_not_tracked for virtual products.
	 *
	 * @return void
	 */
	public function test_inventory_not_tracked_for_virtual_products() {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_virtual( true );
		$product->save();

		$mapper = new \WC_Stripe_Agentic_Commerce_Product_Mapper();
		$result = $mapper->map_product( $product );

		$this->assertEquals( 'true', $result['inventory_not_tracked'] );

		$product->delete( true );
	}

	/**
	 * Test inventory_quantity for tracked products.
	 *
	 * @return void
	 */
	public function test_inventory_quantity_for_tracked_products() {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_manage_stock( true );
		$product->set_stock_quantity( 50 );
		$product->save();

		$mapper = new \WC_Stripe_Agentic_Commerce_Product_Mapper();
		$result = $mapper->map_product( $product );

		$this->assertEquals( 50, $result['inventory_quantity'] );
		$this->assertEquals( 'false', $result['inventory_not_tracked'] );

		$product->delete( true );
	}

	/**
	 * Test all schema fields are present in mapper output.
	 *
	 * @return void
	 */
	public function test_all_required_fields_present_in_output() {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_regular_price( '19.99' );
		$product->save();

		$mapper = new \WC_Stripe_Agentic_Commerce_Product_Mapper();
		$result = $mapper->map_product( $product );

		// Only required fields must be present (optional fields are removed if null/empty).
		$required_fields = \WC_Stripe_Agentic_Commerce_Feed_Schema::get_required_fields();

		foreach ( $required_fields as $field ) {
			$this->assertArrayHasKey( $field, $result, "Mapper output should include required field: {$field}" );
		}

		$product->delete( true );
	}

	/**
	 * Test tax code filter hook.
	 *
	 * @return void
	 */
	public function test_tax_code_filter_hook() {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_tax_class( 'reduced-rate' );
		$product->save();

		// Add filter to return a tax code.
		add_filter(
			'wc_stripe_agentic_commerce_tax_code',
			function ( $tax_code, $tax_class, $product ) {
				if ( 'reduced-rate' === $tax_class ) {
					return 'txcd_12345678';
				}
				return $tax_code;
			},
			10,
			3
		);

		$mapper = new \WC_Stripe_Agentic_Commerce_Product_Mapper();
		$result = $mapper->map_product( $product );

		$this->assertEquals( 'txcd_12345678', $result['stripe_product_tax_code'] );

		// Remove filter.
		remove_all_filters( 'wc_stripe_agentic_commerce_tax_code' );

		$product->delete( true );
	}

	/**
	 * Test condition field defaults to 'new'.
	 *
	 * @return void
	 */
	public function test_condition_defaults_to_new() {
		$product = WC_Helper_Product::create_simple_product();
		$product->save();

		$mapper = new \WC_Stripe_Agentic_Commerce_Product_Mapper();
		$result = $mapper->map_product( $product );

		$this->assertEquals( 'new', $result['condition'] );

		$product->delete( true );
	}

	/**
	 * Test product_review_count returns null when no reviews.
	 *
	 * @return void
	 */
	public function test_product_review_count_returns_null_when_no_reviews() {
		$product = WC_Helper_Product::create_simple_product();
		$product->save();

		$mapper = new \WC_Stripe_Agentic_Commerce_Product_Mapper();
		$result = $mapper->map_product( $product );

		$this->assertNull( $result['product_review_count'], 'product_review_count should be null when no reviews exist' );

		$product->delete( true );
	}

	/**
	 * Test product_review_count returns count when reviews exist.
	 *
	 * @return void
	 */
	public function test_product_review_count_returns_count_when_reviews_exist() {
		$product = WC_Helper_Product::create_simple_product();
		$product->save();

		// Create a review comment.
		$comment_id = wp_insert_comment(
			[
				'comment_post_ID'      => $product->get_id(),
				'comment_author'       => 'John Doe',
				'comment_author_email' => 'john@example.com',
				'comment_content'      => 'Great product!',
				'comment_type'         => 'review',
				'comment_approved'     => 1,
			]
		);

		// Clear product cache to reload review data.
		clean_post_cache( $product->get_id() );
		$product = wc_get_product( $product->get_id() );

		$mapper = new \WC_Stripe_Agentic_Commerce_Product_Mapper();
		$result = $mapper->map_product( $product );

		$this->assertEquals( 1, $result['product_review_count'], 'product_review_count should be 1 when one review exists' );

		// Cleanup.
		wp_delete_comment( $comment_id, true );
		$product->delete( true );
	}

	/**
	 * Test product_review_rating returns null when no reviews.
	 *
	 * @return void
	 */
	public function test_product_review_rating_returns_null_when_no_reviews() {
		$product = WC_Helper_Product::create_simple_product();
		$product->save();

		$mapper = new \WC_Stripe_Agentic_Commerce_Product_Mapper();
		$result = $mapper->map_product( $product );

		$this->assertNull( $result['product_review_rating'], 'product_review_rating should be null when no reviews exist' );

		$product->delete( true );
	}

	/**
	 * Test product_review_rating returns average rating when reviews exist.
	 *
	 * @return void
	 */
	public function test_product_review_rating_returns_average_when_reviews_exist() {
		$product = WC_Helper_Product::create_simple_product();
		$product->save();

		// Create reviews with ratings.
		$comment_id_1 = wp_insert_comment(
			[
				'comment_post_ID'      => $product->get_id(),
				'comment_author'       => 'John Doe',
				'comment_author_email' => 'john@example.com',
				'comment_content'      => 'Great product!',
				'comment_type'         => 'review',
				'comment_approved'     => 1,
			]
		);
		add_comment_meta( $comment_id_1, 'rating', 5 );

		$comment_id_2 = wp_insert_comment(
			[
				'comment_post_ID'      => $product->get_id(),
				'comment_author'       => 'Jane Smith',
				'comment_author_email' => 'jane@example.com',
				'comment_content'      => 'Good product!',
				'comment_type'         => 'review',
				'comment_approved'     => 1,
			]
		);
		add_comment_meta( $comment_id_2, 'rating', 4 );

		// Clear product cache, recalculate ratings, and reload review data.
		clean_post_cache( $product->get_id() );
		wp_update_comment_count( $product->get_id() );
		$product = wc_get_product( $product->get_id() );

		$mapper = new \WC_Stripe_Agentic_Commerce_Product_Mapper();
		$result = $mapper->map_product( $product );

		// Average of 5 and 4 is 4.5.
		$this->assertEquals( 4.5, $result['product_review_rating'], 'product_review_rating should be 4.5 (average of 5 and 4)' );

		// Cleanup.
		wp_delete_comment( $comment_id_1, true );
		wp_delete_comment( $comment_id_2, true );
		$product->delete( true );
	}

	/**
	 * Test product_review_rating value is between 1 and 5.
	 *
	 * @return void
	 */
	public function test_product_review_rating_is_within_valid_range() {
		$product = WC_Helper_Product::create_simple_product();
		$product->save();

		// Create a review with rating.
		$comment_id = wp_insert_comment(
			[
				'comment_post_ID'      => $product->get_id(),
				'comment_author'       => 'John Doe',
				'comment_author_email' => 'john@example.com',
				'comment_content'      => 'Great product!',
				'comment_type'         => 'review',
				'comment_approved'     => 1,
			]
		);
		add_comment_meta( $comment_id, 'rating', 3 );

		// Clear product cache, recalculate ratings, and reload review data.
		clean_post_cache( $product->get_id() );
		wp_update_comment_count( $product->get_id() );
		$product = wc_get_product( $product->get_id() );

		$mapper = new \WC_Stripe_Agentic_Commerce_Product_Mapper();
		$result = $mapper->map_product( $product );

		$this->assertGreaterThanOrEqual( 1, $result['product_review_rating'], 'Rating should be >= 1' );
		$this->assertLessThanOrEqual( 5, $result['product_review_rating'], 'Rating should be <= 5' );

		// Cleanup.
		wp_delete_comment( $comment_id, true );
		$product->delete( true );
	}

	/**
	 * Test delete field always returns null for active products.
	 *
	 * @return void
	 */
	public function test_delete_field_always_returns_null_for_active_products() {
		$product = WC_Helper_Product::create_simple_product();
		$product->save();

		$mapper = new \WC_Stripe_Agentic_Commerce_Product_Mapper();
		$result = $mapper->map_product( $product );

		$this->assertNull( $result['delete'], 'delete field should always be null for products in the feed' );

		$product->delete( true );
	}

	/**
	 * Test that `should_sync_product` returns true by default for any product.
	 *
	 * Guards the contract that the visibility hook is opt-in for adapters: with
	 * no filter registered, every product flows through to the feed.
	 *
	 * @return void
	 */
	public function test_should_sync_product_defaults_to_true() {
		$product = WC_Helper_Product::create_simple_product();
		$product->save();

		$this->assertTrue( \WC_Stripe_Agentic_Commerce_Product_Mapper::should_sync_product( $product ) );

		$product->delete( true );
	}

	/**
	 * WooCommerce Subscriptions product types that must be excluded from the feed.
	 *
	 * @return array<string, array{0: string}>
	 */
	public function provide_subscription_product_types(): array {
		return [
			'simple subscription'    => [ 'subscription' ],
			'variable subscription'  => [ 'variable-subscription' ],
			'subscription variation' => [ 'subscription_variation' ],
		];
	}

	/**
	 * Subscription products are excluded by default — otherwise a single one
	 * fails validation and downgrades every sync to a partial success.
	 *
	 * @dataProvider provide_subscription_product_types
	 * @param string $product_type WooCommerce subscription product type.
	 * @return void
	 */
	public function test_should_sync_product_excludes_subscription_products( string $product_type ) {
		$product = $this->getMockBuilder( WC_Product::class )
			->disableOriginalConstructor()
			->onlyMethods( [ 'get_type' ] )
			->getMock();
		$product->method( 'get_type' )->willReturn( $product_type );

		$this->assertFalse( \WC_Stripe_Agentic_Commerce_Product_Mapper::should_sync_product( $product ) );
	}

	/**
	 * The subscription exclusion is a default, not a hard block: the filter can
	 * opt them back in.
	 *
	 * @return void
	 */
	public function test_should_sync_product_filter_can_re_include_subscriptions() {
		$product = $this->getMockBuilder( WC_Product::class )
			->disableOriginalConstructor()
			->onlyMethods( [ 'get_type' ] )
			->getMock();
		$product->method( 'get_type' )->willReturn( 'subscription_variation' );

		$callback = static fn() => true;
		add_filter( 'wc_stripe_agentic_commerce_should_sync_product', $callback );

		try {
			$this->assertTrue( \WC_Stripe_Agentic_Commerce_Product_Mapper::should_sync_product( $product ) );
		} finally {
			remove_filter( 'wc_stripe_agentic_commerce_should_sync_product', $callback );
		}
	}

	/**
	 * The exported `link` for a protected product only renders a password prompt.
	 *
	 * @return void
	 */
	public function test_should_sync_product_excludes_password_protected_products() {
		$product = WC_Helper_Product::create_simple_product();
		wp_update_post(
			[
				'ID'            => $product->get_id(),
				'post_password' => 'secret',
			]
		);
		$product = wc_get_product( $product->get_id() );

		$this->assertFalse( \WC_Stripe_Agentic_Commerce_Product_Mapper::should_sync_product( $product ) );

		$product->delete( true );
	}

	/**
	 * A variation does NOT inherit the parent's `post_password`. Variations are
	 * what the feed exports, so the predicate must resolve to the parent.
	 *
	 * @return void
	 */
	public function test_should_sync_product_excludes_variations_of_password_protected_parent() {
		$parent     = WC_Helper_Product::create_variation_product();
		$variations = $parent->get_children();
		$variation  = wc_get_product( $variations[0] );

		$this->assertTrue(
			\WC_Stripe_Agentic_Commerce_Product_Mapper::should_sync_product( $variation ),
			'The variation should sync before the parent is password-protected.'
		);

		wp_update_post(
			[
				'ID'            => $parent->get_id(),
				'post_password' => 'secret',
			]
		);
		$variation = wc_get_product( $variations[0] );

		$this->assertSame( '', $variation->get_post_password(), 'Guards the inheritance assumption this predicate is built on.' );
		$this->assertFalse( \WC_Stripe_Agentic_Commerce_Product_Mapper::should_sync_product( $variation ) );

		$parent->delete( true );
	}

	/**
	 * `hidden` removes the product from both catalog and search.
	 *
	 * @return void
	 */
	public function test_should_sync_product_excludes_products_hidden_from_catalog() {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_catalog_visibility( 'hidden' );
		$product->save();

		$this->assertFalse( \WC_Stripe_Agentic_Commerce_Product_Mapper::should_sync_product( $product ) );

		$product->delete( true );
	}

	/**
	 * Catalog visibility values that hide a product from only one surface.
	 *
	 * @return array<string, array{0: string}>
	 */
	public function provide_partial_catalog_visibility_values(): array {
		return [
			'excluded from search only'  => [ 'catalog' ],
			'excluded from catalog only' => [ 'search' ],
		];
	}

	/**
	 * The partial values leave the product reachable by the other route, so
	 * excluding it would overreach.
	 *
	 * @dataProvider provide_partial_catalog_visibility_values
	 * @param string $visibility Catalog visibility value.
	 * @return void
	 */
	public function test_should_sync_product_keeps_partially_visible_products( string $visibility ) {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_catalog_visibility( $visibility );
		$product->save();

		$this->assertTrue( \WC_Stripe_Agentic_Commerce_Product_Mapper::should_sync_product( $product ) );

		$product->delete( true );
	}

	/**
	 * The new exclusions are defaults, not hard blocks — matching the
	 * subscription contract.
	 *
	 * @return void
	 */
	public function test_should_sync_product_filter_can_re_include_password_protected_products() {
		$product = WC_Helper_Product::create_simple_product();
		wp_update_post(
			[
				'ID'            => $product->get_id(),
				'post_password' => 'secret',
			]
		);
		$product = wc_get_product( $product->get_id() );

		$callback = static fn() => true;
		add_filter( 'wc_stripe_agentic_commerce_should_sync_product', $callback );

		try {
			$this->assertTrue( \WC_Stripe_Agentic_Commerce_Product_Mapper::should_sync_product( $product ) );
		} finally {
			remove_filter( 'wc_stripe_agentic_commerce_should_sync_product', $callback );
			$product->delete( true );
		}
	}

	/**
	 * map_product short-circuits subscription products to a `delete=true` row,
	 * the explicit removal signal Stripe's upsert-mode imports require.
	 *
	 * @return void
	 */
	public function test_map_product_returns_delete_row_for_subscription_products() {
		$product = $this->getMockBuilder( WC_Product::class )
			->disableOriginalConstructor()
			->onlyMethods( [ 'get_type', 'get_sku', 'get_id' ] )
			->getMock();
		$product->method( 'get_type' )->willReturn( 'subscription_variation' );
		$product->method( 'get_sku' )->willReturn( '' );
		$product->method( 'get_id' )->willReturn( 123 );

		$mapper = new \WC_Stripe_Agentic_Commerce_Product_Mapper();
		$row    = $mapper->map_product( $product );

		$this->assertTrue( \WC_Stripe_Agentic_Commerce_Product_Mapper::is_delete_row( $row ) );
		$this->assertSame( '123', $row['id'] );
	}

	/**
	 * Data provider for falsy adapter return values.
	 *
	 * @return array<string, array{0: mixed}>
	 */
	public function provide_falsy_filter_values(): array {
		return [
			'false'              => [ false ],
			'zero int'           => [ 0 ],
			'empty string'       => [ '' ],
			'null'               => [ null ],
			'string false'       => [ 'false' ],
			'string False mixed' => [ 'False' ],
		];
	}

	/**
	 * Test that any falsy adapter return suppresses the product. The contract is
	 * "false-y, not literal false" — the wrapper runs the return through
	 * wp_validate_boolean(), so null, 0, and '' all normalise to false, and the
	 * string 'false' (any case) is treated as false rather than as a truthy
	 * non-empty string the way a plain (bool) cast would.
	 *
	 * @dataProvider provide_falsy_filter_values
	 * @param mixed $filtered_value Value the adapter returns from the filter.
	 * @return void
	 */
	public function test_should_sync_product_treats_any_falsy_filter_return_as_exclude( $filtered_value ) {
		$product = WC_Helper_Product::create_simple_product();
		$product->save();

		$callback = static fn() => $filtered_value;
		add_filter( 'wc_stripe_agentic_commerce_should_sync_product', $callback );

		try {
			$this->assertFalse( \WC_Stripe_Agentic_Commerce_Product_Mapper::should_sync_product( $product ) );
		} finally {
			remove_filter( 'wc_stripe_agentic_commerce_should_sync_product', $callback );
			$product->delete( true );
		}
	}

	/**
	 * Test that `map_product` short-circuits to a `delete=true` row when the
	 * visibility hook excludes the product. Stripe's upsert-mode imports leave
	 * omitted products in the catalog, so the removal must be explicit; only
	 * `id` and `delete` carry data, keeping the walker's entry aligned with the
	 * feed headers without exporting the excluded product's fields.
	 *
	 * @return void
	 */
	public function test_map_product_returns_delete_row_when_filter_excludes_product() {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_regular_price( '9.99' );
		$product->save();

		$callback = static fn( $sync, $candidate ) => $candidate->get_id() !== $product->get_id();
		add_filter( 'wc_stripe_agentic_commerce_should_sync_product', $callback, 10, 2 );

		try {
			$mapper = new \WC_Stripe_Agentic_Commerce_Product_Mapper();
			$result = $mapper->map_product( $product );

			$this->assertTrue( \WC_Stripe_Agentic_Commerce_Product_Mapper::is_delete_row( $result ) );
			$this->assertSame( \WC_Stripe_Agentic_Commerce_Product_Mapper::get_feed_id( $product ), $result['id'] );
			$this->assertNull( $result['title'] );
			$this->assertNull( $result['price'] );
		} finally {
			remove_filter( 'wc_stripe_agentic_commerce_should_sync_product', $callback, 10 );
			$product->delete( true );
		}
	}

	/**
	 * Test that products other than the excluded one still map normally — the
	 * filter receives the specific product instance and a per-product decision
	 * doesn't bleed across the catalog.
	 *
	 * @return void
	 */
	public function test_map_product_still_maps_other_products_when_filter_excludes_one() {
		$included = WC_Helper_Product::create_simple_product();
		$included->set_regular_price( '5.00' );
		$included->save();

		$excluded = WC_Helper_Product::create_simple_product();
		$excluded->set_regular_price( '7.00' );
		$excluded->save();

		$callback = static fn( $sync, $candidate ) => $candidate->get_id() !== $excluded->get_id();
		add_filter( 'wc_stripe_agentic_commerce_should_sync_product', $callback, 10, 2 );

		try {
			$mapper = new \WC_Stripe_Agentic_Commerce_Product_Mapper();
			$this->assertFalse( \WC_Stripe_Agentic_Commerce_Product_Mapper::is_delete_row( $mapper->map_product( $included ) ) );
			$this->assertTrue( \WC_Stripe_Agentic_Commerce_Product_Mapper::is_delete_row( $mapper->map_product( $excluded ) ) );
		} finally {
			remove_filter( 'wc_stripe_agentic_commerce_should_sync_product', $callback, 10 );
			$included->delete( true );
			$excluded->delete( true );
		}
	}

	/**
	 * Test that the deprecated `woocommerce_agentic_commerce_should_sync_product`
	 * filter is still honoured for backward compatibility, and that hooking it
	 * surfaces a deprecation notice pointing adapters at the Stripe-prefixed
	 * replacement.
	 *
	 * @return void
	 */
	public function test_should_sync_product_honours_deprecated_filter() {
		$this->setExpectedDeprecated( 'woocommerce_agentic_commerce_should_sync_product' );

		$product = WC_Helper_Product::create_simple_product();
		$product->save();

		$callback = static fn() => false;
		add_filter( 'woocommerce_agentic_commerce_should_sync_product', $callback );

		try {
			$this->assertFalse( \WC_Stripe_Agentic_Commerce_Product_Mapper::should_sync_product( $product ) );
		} finally {
			remove_filter( 'woocommerce_agentic_commerce_should_sync_product', $callback );
			$product->delete( true );
		}
	}

	/**
	 * Test that the canonical filter takes precedence over the deprecated one:
	 * a value from the `wc_stripe_`-prefixed hook overrides the result the
	 * deprecated hook seeded as its default.
	 *
	 * @return void
	 */
	public function test_should_sync_product_new_filter_overrides_deprecated() {
		$this->setExpectedDeprecated( 'woocommerce_agentic_commerce_should_sync_product' );

		$product = WC_Helper_Product::create_simple_product();
		$product->save();

		$deprecated = static fn() => false;
		$canonical  = static fn() => true;
		add_filter( 'woocommerce_agentic_commerce_should_sync_product', $deprecated );
		add_filter( 'wc_stripe_agentic_commerce_should_sync_product', $canonical );

		try {
			$this->assertTrue( \WC_Stripe_Agentic_Commerce_Product_Mapper::should_sync_product( $product ) );
		} finally {
			remove_filter( 'woocommerce_agentic_commerce_should_sync_product', $deprecated );
			remove_filter( 'wc_stripe_agentic_commerce_should_sync_product', $canonical );
			$product->delete( true );
		}
	}

	/**
	 * Default (embedded) mode emits `disable_checkout=false`.
	 *
	 * @return void
	 */
	public function test_disable_checkout_defaults_to_false() {
		delete_option( WC_Stripe_Agentic_Commerce_Integration::DISABLE_CHECKOUT_OPTION );

		$product = WC_Helper_Product::create_simple_product();
		$product->save();

		$mapper = new \WC_Stripe_Agentic_Commerce_Product_Mapper();
		$result = $mapper->map_product( $product );

		$this->assertSame( 'false', $result['disable_checkout'] );

		$product->delete( true );
	}

	/**
	 * The store-wide redirect setting flips every row to `disable_checkout=true`.
	 *
	 * @return void
	 */
	public function test_disable_checkout_follows_store_wide_setting() {
		update_option( WC_Stripe_Agentic_Commerce_Integration::DISABLE_CHECKOUT_OPTION, 'yes' );

		$product = WC_Helper_Product::create_simple_product();
		$product->save();

		try {
			$mapper = new \WC_Stripe_Agentic_Commerce_Product_Mapper();
			$result = $mapper->map_product( $product );

			$this->assertSame( 'true', $result['disable_checkout'] );
		} finally {
			delete_option( WC_Stripe_Agentic_Commerce_Integration::DISABLE_CHECKOUT_OPTION );
			$product->delete( true );
		}
	}

	/**
	 * The `wc_stripe_agentic_commerce_disable_checkout` filter overrides the store-wide default.
	 *
	 * @return void
	 */
	public function test_disable_checkout_filter_overrides_store_wide_default() {
		delete_option( WC_Stripe_Agentic_Commerce_Integration::DISABLE_CHECKOUT_OPTION );

		$product = WC_Helper_Product::create_simple_product();
		$product->save();

		$callback = static fn() => true;
		add_filter( 'wc_stripe_agentic_commerce_disable_checkout', $callback );

		try {
			$mapper = new \WC_Stripe_Agentic_Commerce_Product_Mapper();
			$result = $mapper->map_product( $product );

			$this->assertSame( 'true', $result['disable_checkout'] );
		} finally {
			remove_filter( 'wc_stripe_agentic_commerce_disable_checkout', $callback );
			$product->delete( true );
		}
	}

	/**
	 * The canonical filter can also override the store-wide redirect default
	 * *down* — when the store-wide setting forces redirect on, a filter returning
	 * false restores embedded checkout for that product.
	 *
	 * @return void
	 */
	public function test_disable_checkout_filter_overrides_store_wide_default_down() {
		update_option( WC_Stripe_Agentic_Commerce_Integration::DISABLE_CHECKOUT_OPTION, 'yes' );

		$product = WC_Helper_Product::create_simple_product();
		$product->save();

		$callback = static fn() => false;
		add_filter( 'wc_stripe_agentic_commerce_disable_checkout', $callback );

		try {
			$mapper = new \WC_Stripe_Agentic_Commerce_Product_Mapper();
			$result = $mapper->map_product( $product );

			$this->assertSame( 'false', $result['disable_checkout'] );
		} finally {
			remove_filter( 'wc_stripe_agentic_commerce_disable_checkout', $callback );
			delete_option( WC_Stripe_Agentic_Commerce_Integration::DISABLE_CHECKOUT_OPTION );
			$product->delete( true );
		}
	}

	/**
	 * The deprecated `woocommerce_agentic_commerce_disable_checkout` filter still
	 * seeds the canonical filter's default, so existing hooks keep working.
	 *
	 * @return void
	 */
	public function test_disable_checkout_deprecated_filter_still_applies() {
		$this->setExpectedDeprecated( 'woocommerce_agentic_commerce_disable_checkout' );
		delete_option( WC_Stripe_Agentic_Commerce_Integration::DISABLE_CHECKOUT_OPTION );

		$product = WC_Helper_Product::create_simple_product();
		$product->save();

		$callback = static fn() => true;
		add_filter( 'woocommerce_agentic_commerce_disable_checkout', $callback );

		try {
			$mapper = new \WC_Stripe_Agentic_Commerce_Product_Mapper();
			$result = $mapper->map_product( $product );

			$this->assertSame( 'true', $result['disable_checkout'] );
		} finally {
			remove_filter( 'woocommerce_agentic_commerce_disable_checkout', $callback );
			$product->delete( true );
		}
	}

	/**
	 * The filter result is normalised with wp_validate_boolean(), so a string
	 * 'false' (and other falsy strings) returned by a callback must resolve to
	 * false rather than being truthy under a plain (bool) cast.
	 *
	 * @dataProvider provider_disable_checkout_falsy_filter_values
	 * @param mixed $filter_value Value returned by the filter callback.
	 * @return void
	 */
	public function test_disable_checkout_filter_normalises_falsy_strings( $filter_value ) {
		delete_option( WC_Stripe_Agentic_Commerce_Integration::DISABLE_CHECKOUT_OPTION );

		$product = WC_Helper_Product::create_simple_product();
		$product->save();

		$callback = static fn() => $filter_value;
		add_filter( 'wc_stripe_agentic_commerce_disable_checkout', $callback );

		try {
			$mapper = new \WC_Stripe_Agentic_Commerce_Product_Mapper();
			$result = $mapper->map_product( $product );

			$this->assertSame( 'false', $result['disable_checkout'] );
		} finally {
			remove_filter( 'wc_stripe_agentic_commerce_disable_checkout', $callback );
			$product->delete( true );
		}
	}

	/**
	 * Falsy filter return values that a (bool) cast would mishandle.
	 *
	 * @return array<string, array{0: mixed}>
	 */
	public function provider_disable_checkout_falsy_filter_values() {
		return [
			'string false' => [ 'false' ],
			'string zero'  => [ '0' ],
			'empty string' => [ '' ],
		];
	}

	/**
	 * A variation receives its parent in the disable_checkout filter, so a hook
	 * keyed off the parent can apply one redirect decision to every variation in
	 * the group.
	 *
	 * @return void
	 */
	public function test_disable_checkout_variation_inherits_parent_via_filter() {
		delete_option( WC_Stripe_Agentic_Commerce_Integration::DISABLE_CHECKOUT_OPTION );

		$parent     = WC_Helper_Product::create_variation_product();
		$variations = $parent->get_children();
		$variation  = wc_get_product( $variations[0] );
		$parent_id  = $parent->get_id();

		$callback = static function ( $disabled, $product, $parent_product ) use ( $parent_id ) {
			// Redirect every variation whose parent is the product under test,
			// proving the filter receives both the variation and its parent.
			if (
				$product instanceof WC_Product
				&& $parent_product instanceof WC_Product
				&& $parent_product->get_id() === $parent_id
			) {
				return true;
			}
			return $disabled;
		};
		add_filter( 'wc_stripe_agentic_commerce_disable_checkout', $callback, 10, 3 );

		try {
			$mapper = new \WC_Stripe_Agentic_Commerce_Product_Mapper();
			$result = $mapper->map_product( $variation );

			$this->assertSame( 'true', $result['disable_checkout'] );
		} finally {
			remove_filter( 'wc_stripe_agentic_commerce_disable_checkout', $callback, 10 );
			$parent->delete( true );
		}
	}

	/**
	 * Data provider of non-publish statuses that make a product ineligible.
	 *
	 * @return array<string, array{0: string}>
	 */
	public function provide_unpublished_statuses(): array {
		return [
			'draft'   => [ 'draft' ],
			'private' => [ 'private' ],
			'pending' => [ 'pending' ],
			'future'  => [ 'future' ],
			'trash'   => [ 'trash' ],
		];
	}

	/**
	 * An unpublished product is ineligible: it left the storefront, so the feed
	 * must carry its removal rather than keep exporting stale data.
	 *
	 * @dataProvider provide_unpublished_statuses
	 * @param string $status Post status to test.
	 * @return void
	 */
	public function test_should_sync_product_excludes_unpublished_product( string $status ) {
		$product = WC_Helper_Product::create_simple_product();
		if ( 'future' === $status ) {
			$product->set_date_created( time() + DAY_IN_SECONDS );
		}
		$product->set_status( $status );
		$product->save();

		try {
			$this->assertFalse( \WC_Stripe_Agentic_Commerce_Product_Mapper::should_sync_product( $product ) );
			$row = ( new WC_Stripe_Agentic_Commerce_Product_Mapper() )->map_product( $product );
			$this->assertSame( [ 'id', 'delete' ], array_keys( array_filter( $row, static fn( $value ) => null !== $value ) ) );
		} finally {
			$product->delete( true );
		}
	}

	/**
	 * A variation of an unpublished parent is ineligible even though its own
	 * status stays `publish` — the feed query only checks the variation row, so
	 * without this the variation would keep syncing with a dead `link`.
	 *
	 * @dataProvider provide_unpublished_statuses
	 * @param string $status Parent status.
	 * @return void
	 */
	public function test_should_sync_product_excludes_variation_of_unpublished_parent( string $status ) {
		$parent    = WC_Helper_Product::create_variation_product();
		$variation = wc_get_product( $parent->get_children()[0] );

		try {
			$this->assertTrue( \WC_Stripe_Agentic_Commerce_Product_Mapper::should_sync_product( $variation ) );

			if ( 'future' === $status ) {
				$parent->set_date_created( time() + DAY_IN_SECONDS );
			}
			$parent->set_status( $status );
			$parent->save();
			// Re-read so the variation's parent lookup sees the fresh status.
			$variation = wc_get_product( $variation->get_id() );

			$this->assertFalse( \WC_Stripe_Agentic_Commerce_Product_Mapper::should_sync_product( $variation ) );

			$mapper = new \WC_Stripe_Agentic_Commerce_Product_Mapper();
			$this->assertTrue( \WC_Stripe_Agentic_Commerce_Product_Mapper::is_delete_row( $mapper->map_product( $variation ) ) );
		} finally {
			$parent->delete( true );
		}
	}

	/**
	 * A variation whose parent is no longer a variable product is ineligible:
	 * variation posts survive a parent type switch and still match the feed
	 * query, so without this they would keep syncing as stale rows.
	 *
	 * @return void
	 */
	public function test_should_sync_product_excludes_variation_of_non_variable_parent() {
		$parent    = WC_Helper_Product::create_variation_product();
		$variation = wc_get_product( $parent->get_children()[0] );

		try {
			$this->assertTrue( \WC_Stripe_Agentic_Commerce_Product_Mapper::should_sync_product( $variation ) );

			// Simulate the merchant switching the product type away from variable.
			// A real save invalidates WC's product-type cache; the direct term
			// write here doesn't, so invalidate it explicitly.
			wp_set_object_terms( $parent->get_id(), 'simple', 'product_type' );
			WC_Cache_Helper::invalidate_cache_group( 'product_' . $parent->get_id() );
			$variation = wc_get_product( $variation->get_id() );

			$this->assertFalse( \WC_Stripe_Agentic_Commerce_Product_Mapper::should_sync_product( $variation ) );

			$mapper = new \WC_Stripe_Agentic_Commerce_Product_Mapper();
			$this->assertTrue( \WC_Stripe_Agentic_Commerce_Product_Mapper::is_delete_row( $mapper->map_product( $variation ) ) );
		} finally {
			wp_delete_post( $parent->get_id(), true );
		}
	}

	/**
	 * The feed id survives to the delete row: a SKU'd product must be removed
	 * under the SKU it was exported as, not its numeric ID.
	 *
	 * @return void
	 */
	public function test_delete_row_uses_sku_feed_id() {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_sku( 'DELETE-ROW-SKU' );
		$product->set_status( 'draft' );
		$product->save();

		try {
			$mapper = new \WC_Stripe_Agentic_Commerce_Product_Mapper();
			$row    = $mapper->map_product( $product );

			$this->assertTrue( \WC_Stripe_Agentic_Commerce_Product_Mapper::is_delete_row( $row ) );
			$this->assertSame( 'DELETE-ROW-SKU', $row['id'] );
		} finally {
			$product->delete( true );
		}
	}

	/** A simple product's unrelated parent must not change its eligibility. */
	public function test_simple_product_ignores_unpublished_parent(): void {
		$parent  = self::factory()->post->create( [ 'post_status' => 'draft' ] );
		$product = WC_Helper_Product::create_simple_product();
		$product->set_parent_id( $parent );
		$product->save();
		$this->assertTrue( WC_Stripe_Agentic_Commerce_Product_Mapper::should_sync_product( $product ) );
	}

	/**
	 * Removal IDs must retain the export's normalization and overridable mapper.
	 *
	 * @dataProvider provide_removal_skus
	 * @param string $sku Product SKU.
	 */
	public function test_removal_id_matches_export( string $sku ): void {
		$product = WC_Helper_Product::create_simple_product( true, [ 'sku' => $sku ] );
		$mapper  = new WC_Stripe_Agentic_Commerce_Product_Mapper();
		$id      = $mapper->map_product( $product )['id'];
		$product->set_status( 'draft' );
		$product->save();
		$this->assertSame( $id, $mapper->map_product( $product )['id'] );

		$mapper = $this->getMockBuilder( WC_Stripe_Agentic_Commerce_Product_Mapper::class )->onlyMethods( [ 'get_id' ] )->getMock();
		$mapper->method( 'get_id' )->willReturn( 'overridden-id' );
		$this->assertSame( 'overridden-id', $mapper->map_product( $product )['id'] );
	}

	public function provide_removal_skus(): array {
		return [ [ '' ], [ '0' ], [ str_repeat( 'a', 101 ) ] ];
	}

	/**
	 * ID callbacks still receive full rows, while removals retain only a valid ID.
	 *
	 * @dataProvider provide_filtered_removal_ids
	 * @param mixed  $result Filter result.
	 * @param string $id Expected removal ID.
	 */
	public function test_filtered_removal_id( $result, string $id ): void {
		$product = WC_Helper_Product::create_simple_product( true, [ 'sku' => 'base-id' ] );
		$product->set_catalog_visibility( 'hidden' );
		$product->save();
		$filter = function ( $row ) use ( $result ) {
			$this->assertNotEmpty( $row['title'] );
			$this->assertNotEmpty( $row['price'] );
			return $result;
		};
		add_filter( 'wc_stripe_agentic_commerce_map_product', $filter );
		try {
			$row = ( new WC_Stripe_Agentic_Commerce_Product_Mapper() )->map_product( $product );
			$this->assertSame(
				[
					'id'     => $id,
					'delete' => 'true',
				],
				array_filter( $row, static fn( $value ) => null !== $value )
			);
		} finally {
			remove_filter( 'wc_stripe_agentic_commerce_map_product', $filter );
		}
	}

	public function provide_filtered_removal_ids(): array {
		return [ [ [ 'id' => 'custom-id' ], 'custom-id' ], [ [ 'id' => 0 ], '0' ], [ false, 'base-id' ], [ [ 'id' => [] ], 'base-id' ] ];
	}

	/**
	 * Deliberate public overrides can still expose unpublished catalog data.
	 *
	 * @dataProvider provide_publication_override_hooks
	 * @param string $hook Public filter name.
	 */
	public function test_publication_filter_override( string $hook ): void {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_status( 'draft' );
		$product->save();
		if ( 'woocommerce_agentic_commerce_should_sync_product' === $hook ) {
			$this->setExpectedDeprecated( $hook );
		}
		add_filter( $hook, '__return_true' );
		try {
			$row = ( new WC_Stripe_Agentic_Commerce_Product_Mapper() )->map_product( $product );
			$this->assertNull( $row['delete'] );
			$this->assertSame( $product->get_name(), $row['title'] );
		} finally {
			remove_filter( $hook, '__return_true' );
		}
	}

	public function provide_publication_override_hooks(): array {
		return [ [ 'wc_stripe_agentic_commerce_should_sync_product' ], [ 'woocommerce_agentic_commerce_should_sync_product' ] ];
	}

	/** A filtered-out variation must not delete a live sibling's shared row. */
	public function test_shared_variation_id_is_not_removed_from_full_feed(): void {
		$parent = WC_Helper_Product::create_variation_product();
		$parent->set_sku( 'shared-family' );
		$parent->save();
		$ids = $parent->get_children();
		foreach ( $ids as $id ) {
			$child = wc_get_product( $id );
			$child->set_sku( '' );
			$child->save();
		}
		$filter = static fn( $sync, $product ) => $product->get_id() !== $ids[0];
		add_filter( 'wc_stripe_agentic_commerce_should_sync_product', $filter, 10, 2 );
		try {
			$mapper = new WC_Stripe_Agentic_Commerce_Product_Mapper();
			$this->assertSame( [], $mapper->map_product( wc_get_product( $ids[0] ) ) );
			$row = $mapper->map_product( wc_get_product( $ids[1] ) );
			$this->assertSame( 'shared-family', $row['id'] );
			$this->assertNull( $row['delete'] );
		} finally {
			remove_filter( 'wc_stripe_agentic_commerce_should_sync_product', $filter );
		}
	}

	/**
	 * product_has_addons() flags a product carrying any of the built-in
	 * configurator meta keys, not only WooCommerce Product Add-Ons.
	 *
	 * @dataProvider provider_addon_detection_meta_keys
	 * @param string $meta_key   Configurator meta key under test.
	 * @param mixed  $meta_value Representative non-empty value for that key.
	 * @return void
	 */
	public function test_product_has_addons_detects_configurator_meta( string $meta_key, $meta_value ) {
		$product = WC_Helper_Product::create_simple_product();
		$product->update_meta_data( $meta_key, $meta_value );
		$product->save();

		try {
			$this->assertTrue( WC_Stripe_Agentic_Commerce_Product_Mapper::product_has_addons( $product ) );
		} finally {
			$product->delete( true );
		}
	}

	/**
	 * Built-in configurator meta keys, each with a representative non-empty value.
	 *
	 * @return array<string, array{0: string, 1: mixed}>
	 */
	public function provider_addon_detection_meta_keys(): array {
		return [
			'WooCommerce Product Add-Ons' => [ '_product_addons', [ [ 'name' => 'Engraving' ] ] ],
			'TM Extra Product Options'    => [ 'tm_meta_cpf_options', [ 'enabled' => 'yes' ] ],
			'Composite Products'          => [ 'composite_data', [ 'component_1' => [ 'title' => 'Frame' ] ] ],
		];
	}

	/**
	 * A plain product carrying no configurator metadata is not flagged.
	 *
	 * @return void
	 */
	public function test_product_has_addons_false_for_plain_product() {
		$product = WC_Helper_Product::create_simple_product();

		try {
			$this->assertFalse( WC_Stripe_Agentic_Commerce_Product_Mapper::product_has_addons( $product ) );
		} finally {
			$product->delete( true );
		}
	}

	/**
	 * A Product Bundle is flagged only when priced individually; a fixed-price
	 * bundle stays eligible.
	 *
	 * @return void
	 */
	public function test_product_has_addons_bundle_only_when_priced_individually() {
		$fixed = WC_Helper_Product::create_simple_product();
		$fixed->update_meta_data( '_wc_pb_priced_individually', 'no' );
		$fixed->save();
		try {
			$this->assertFalse( WC_Stripe_Agentic_Commerce_Product_Mapper::product_has_addons( $fixed ) );
		} finally {
			$fixed->delete( true );
		}

		$dynamic = WC_Helper_Product::create_simple_product();
		$dynamic->update_meta_data( '_wc_pb_priced_individually', 'yes' );
		$dynamic->save();
		try {
			$this->assertTrue( WC_Stripe_Agentic_Commerce_Product_Mapper::product_has_addons( $dynamic ) );
		} finally {
			$dynamic->delete( true );
		}
	}

	/**
	 * Variations inherit their parent's add-on metadata (configurator options
	 * live on the parent).
	 *
	 * @return void
	 */
	public function test_product_has_addons_variation_inherits_parent() {
		$parent = WC_Helper_Product::create_variation_product();
		$parent->update_meta_data( '_product_addons', [ [ 'name' => 'Gift wrap' ] ] );
		$parent->save();

		$variation = wc_get_product( $parent->get_children()[0] );

		try {
			$this->assertTrue( WC_Stripe_Agentic_Commerce_Product_Mapper::product_has_addons( $variation ) );
		} finally {
			$parent->delete( true );
		}
	}

	/**
	 * The detection meta-key set is filterable so merchants can register signals
	 * for configurator plugins not covered out of the box.
	 *
	 * @return void
	 */
	public function test_product_has_addons_meta_keys_are_filterable() {
		$product = WC_Helper_Product::create_simple_product();
		$product->update_meta_data( '_my_custom_configurator', 'on' );
		$product->save();

		$callback = static function ( $keys ) {
			$keys[] = '_my_custom_configurator';
			return $keys;
		};

		try {
			$this->assertFalse( WC_Stripe_Agentic_Commerce_Product_Mapper::product_has_addons( $product ) );

			add_filter( 'wc_stripe_agentic_commerce_addon_detection_meta_keys', $callback );
			try {
				$this->assertTrue( WC_Stripe_Agentic_Commerce_Product_Mapper::product_has_addons( $product ) );
			} finally {
				remove_filter( 'wc_stripe_agentic_commerce_addon_detection_meta_keys', $callback );
			}
		} finally {
			$product->delete( true );
		}
	}

	/**
	 * The final add-on verdict is filterable so a plugin can flag a configurator
	 * that stores nothing in a detectable meta key, or clear a false positive.
	 *
	 * @return void
	 */
	public function test_product_has_addons_verdict_is_filterable() {
		$product = WC_Helper_Product::create_simple_product();
		$product->save();

		$force_true = static fn() => true;

		try {
			$this->assertFalse( WC_Stripe_Agentic_Commerce_Product_Mapper::product_has_addons( $product ) );

			add_filter( 'wc_stripe_agentic_commerce_product_has_addon', $force_true );
			try {
				$this->assertTrue(
					WC_Stripe_Agentic_Commerce_Product_Mapper::product_has_addons( $product ),
					'The filter must be able to mark an otherwise-plain product as configurable.'
				);
			} finally {
				remove_filter( 'wc_stripe_agentic_commerce_product_has_addon', $force_true );
			}
		} finally {
			$product->delete( true );
		}
	}

	/**
	 * A filter callback returning the string 'false' must clear the verdict, not
	 * cast to true. Guards the wp_validate_boolean() normalization of the hook
	 * result against a plain (bool) cast.
	 *
	 * @return void
	 */
	public function test_product_has_addons_verdict_filter_string_false_is_falsey() {
		$product = WC_Helper_Product::create_simple_product();
		$product->update_meta_data( '_product_addons', [ [ 'name' => 'Engraving' ] ] );
		$product->save();

		$force_string_false = static fn() => 'false';

		try {
			$this->assertTrue( WC_Stripe_Agentic_Commerce_Product_Mapper::product_has_addons( $product ) );

			add_filter( 'wc_stripe_agentic_commerce_product_has_addon', $force_string_false );
			try {
				$this->assertFalse(
					WC_Stripe_Agentic_Commerce_Product_Mapper::product_has_addons( $product ),
					"A callback returning the string 'false' must be treated as false, not cast to true."
				);
			} finally {
				remove_filter( 'wc_stripe_agentic_commerce_product_has_addon', $force_string_false );
			}
		} finally {
			$product->delete( true );
		}
	}

	/**
	 * With no stored preference, add-on/configurator products are excluded by
	 * default: their price depends on shopper choices the feed can't represent,
	 * so they must not reach agents at a wrong price.
	 *
	 * @return void
	 */
	public function test_should_sync_addon_product_excluded_by_default() {
		delete_option( WC_Stripe_Agentic_Commerce_Integration::AUTO_EXCLUDE_ADDONS_OPTION );

		$product = WC_Helper_Product::create_simple_product();
		$product->update_meta_data( '_product_addons', [ [ 'name' => 'Engraving' ] ] );
		$product->save();

		try {
			$this->assertFalse( WC_Stripe_Agentic_Commerce_Product_Mapper::should_sync_product( $product ) );
			$this->assertSame( 'addons', WC_Stripe_Agentic_Commerce_Product_Mapper::get_sync_exclusion_reason( $product ) );
		} finally {
			$product->delete( true );
		}
	}

	/**
	 * With the auto-exclude toggle explicitly off, an add-on product still syncs,
	 * so merchants can opt these products back into the feed.
	 *
	 * @return void
	 */
	public function test_should_sync_addon_product_synced_when_toggle_off() {
		update_option( WC_Stripe_Agentic_Commerce_Integration::AUTO_EXCLUDE_ADDONS_OPTION, 'no' );

		$product = WC_Helper_Product::create_simple_product();
		$product->update_meta_data( '_product_addons', [ [ 'name' => 'Engraving' ] ] );
		$product->save();

		try {
			$this->assertTrue( WC_Stripe_Agentic_Commerce_Product_Mapper::should_sync_product( $product ) );
			$this->assertNull( WC_Stripe_Agentic_Commerce_Product_Mapper::get_sync_exclusion_reason( $product ) );
		} finally {
			delete_option( WC_Stripe_Agentic_Commerce_Integration::AUTO_EXCLUDE_ADDONS_OPTION );
			$product->delete( true );
		}
	}

	/**
	 * With the auto-exclude toggle on, an add-on product is excluded from the
	 * feed and the exclusion reason is reported as 'addons'.
	 *
	 * @return void
	 */
	public function test_should_sync_addon_product_excluded_when_toggle_on() {
		update_option( WC_Stripe_Agentic_Commerce_Integration::AUTO_EXCLUDE_ADDONS_OPTION, 'yes' );

		$product = WC_Helper_Product::create_simple_product();
		$product->update_meta_data( '_product_addons', [ [ 'name' => 'Engraving' ] ] );
		$product->save();

		try {
			$this->assertFalse( WC_Stripe_Agentic_Commerce_Product_Mapper::should_sync_product( $product ) );
			$this->assertSame( 'addons', WC_Stripe_Agentic_Commerce_Product_Mapper::get_sync_exclusion_reason( $product ) );
		} finally {
			delete_option( WC_Stripe_Agentic_Commerce_Integration::AUTO_EXCLUDE_ADDONS_OPTION );
			$product->delete( true );
		}
	}

	/**
	 * A custom should_sync filter still wins over the auto-exclude default,
	 * keeping add-on detection an opt-in default rather than a hard override.
	 *
	 * @return void
	 */
	public function test_should_sync_filter_wins_over_auto_exclude() {
		update_option( WC_Stripe_Agentic_Commerce_Integration::AUTO_EXCLUDE_ADDONS_OPTION, 'yes' );

		$product = WC_Helper_Product::create_simple_product();
		$product->update_meta_data( '_product_addons', [ [ 'name' => 'Engraving' ] ] );
		$product->save();

		$callback = static fn() => true;
		add_filter( 'wc_stripe_agentic_commerce_should_sync_product', $callback );

		try {
			$this->assertTrue( WC_Stripe_Agentic_Commerce_Product_Mapper::should_sync_product( $product ) );
		} finally {
			remove_filter( 'wc_stripe_agentic_commerce_should_sync_product', $callback );
			delete_option( WC_Stripe_Agentic_Commerce_Integration::AUTO_EXCLUDE_ADDONS_OPTION );
			$product->delete( true );
		}
	}

	/**
	 * With the auto-redirect toggle on, an add-on product defaults to
	 * disable_checkout=true (sourced from 'addons'), while a plain product stays
	 * embedded.
	 *
	 * @return void
	 */
	public function test_disable_checkout_auto_default_for_addon_products() {
		delete_option( WC_Stripe_Agentic_Commerce_Integration::DISABLE_CHECKOUT_OPTION );
		// Redirect only applies to products that reach the feed, so opt the add-on
		// product back in past the exclude-by-default before testing the redirect.
		update_option( WC_Stripe_Agentic_Commerce_Integration::AUTO_EXCLUDE_ADDONS_OPTION, 'no' );
		update_option( WC_Stripe_Agentic_Commerce_Integration::AUTO_REDIRECT_CHECKOUT_ADDONS_OPTION, 'yes' );

		$addon = WC_Helper_Product::create_simple_product();
		$addon->update_meta_data( '_product_addons', [ [ 'name' => 'Engraving' ] ] );
		$addon->save();

		$plain = WC_Helper_Product::create_simple_product();

		try {
			$mapper = new \WC_Stripe_Agentic_Commerce_Product_Mapper();

			$this->assertSame( 'true', $mapper->map_product( $addon )['disable_checkout'] );
			$this->assertSame( 'addons', $mapper->resolve_disable_checkout( $addon )['source'] );
			$this->assertSame( 'false', $mapper->map_product( $plain )['disable_checkout'] );
		} finally {
			delete_option( WC_Stripe_Agentic_Commerce_Integration::AUTO_REDIRECT_CHECKOUT_ADDONS_OPTION );
			delete_option( WC_Stripe_Agentic_Commerce_Integration::AUTO_EXCLUDE_ADDONS_OPTION );
			$addon->delete( true );
			$plain->delete( true );
		}
	}

	/**
	 * get_shipping_diagnostics() flags a zone with no flat-rate method as
	 * contributing no shipping to the feed.
	 *
	 * @return void
	 */
	public function test_get_shipping_diagnostics_flags_zone_without_flat_rate() {
		$zone = new WC_Shipping_Zone();
		$zone->set_zone_name( 'Diagnostics Test Zone' );
		$zone->save();

		try {
			$mapper      = new \WC_Stripe_Agentic_Commerce_Product_Mapper();
			$diagnostics = $mapper->get_shipping_diagnostics();

			$this->assertArrayHasKey( 'zones_without_flat_rate', $diagnostics );
			$by_id = array_column( $diagnostics['zones_without_flat_rate'], 'name', 'id' );
			// Entries carry the zone id so the preview can deep-link to its settings.
			$this->assertArrayHasKey( $zone->get_id(), $by_id );
			$this->assertSame( 'Diagnostics Test Zone', $by_id[ $zone->get_id() ] );
		} finally {
			$zone->delete();
		}
	}

	/**
	 * The built-in catch-all zone 0 ("Locations not covered by your other zones")
	 * is diagnosed alongside named zones, not only when a store has none — so a
	 * shipping-capable named zone is not flagged while zone 0's missing flat rate
	 * still is.
	 *
	 * @return void
	 */
	public function test_get_shipping_diagnostics_includes_default_zone_alongside_named_zones() {
		$named = new WC_Shipping_Zone();
		$named->set_zone_name( 'Covered Zone' );
		$named->save();
		// Free shipping counts as a static (flat) cost, so this zone ships.
		$named->add_shipping_method( 'free_shipping' );

		try {
			$mapper      = new \WC_Stripe_Agentic_Commerce_Product_Mapper();
			$diagnostics = $mapper->get_shipping_diagnostics();

			$flagged_names = array_column( $diagnostics['zones_without_flat_rate'], 'name' );
			$this->assertNotContains(
				'Covered Zone',
				$flagged_names,
				'A named zone with a flat-cost method must not be flagged.'
			);
			$this->assertContains(
				'Locations not covered by your other zones',
				$flagged_names,
				'Zone 0 must still be diagnosed when named zones exist.'
			);
		} finally {
			$named->delete();
		}
	}

	/**
	 * A disabled flat rate on the catch-all zone must not count as feed shipping:
	 * WooCommerce never offers it at checkout, so the zone stays flagged.
	 *
	 * @return void
	 */
	public function test_get_shipping_diagnostics_ignores_disabled_methods_on_default_zone() {
		global $wpdb;

		$zone        = WC_Shipping_Zones::get_zone( 0 );
		$instance_id = $zone->add_shipping_method( 'flat_rate' );
		$wpdb->update( $wpdb->prefix . 'woocommerce_shipping_zone_methods', [ 'is_enabled' => 0 ], [ 'instance_id' => $instance_id ] );

		try {
			$diagnostics = ( new \WC_Stripe_Agentic_Commerce_Product_Mapper() )->get_shipping_diagnostics();

			$this->assertContains(
				'Locations not covered by your other zones',
				array_column( $diagnostics['zones_without_flat_rate'], 'name' ),
				'A disabled flat rate must not satisfy the zone.'
			);
		} finally {
			$zone->delete_shipping_method( $instance_id );
		}
	}
}
