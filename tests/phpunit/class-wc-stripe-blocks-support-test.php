<?php

use Automattic\WooCommerce\StoreApi\Legacy;
use Automattic\WooCommerce\StoreApi\Payments\PaymentContext;
use Automattic\WooCommerce\StoreApi\Payments\PaymentResult;

/**
 * Unit tests for WC_Stripe_Blocks_Support.
 */
class WC_Stripe_Blocks_Support_Test extends WP_UnitTestCase {

	/**
	 * The gateway instance cached on the WC_Stripe singleton before a test swaps it out.
	 *
	 * @var WC_Stripe_UPE_Payment_Gateway|null
	 */
	private $original_main_gateway = null;

	/**
	 * Script handles registered by a test, deregistered in tearDown.
	 *
	 * @var string[]
	 */
	private $registered_test_scripts = [];

	/**
	 * Blocks-support instances that registered hooks via initialize(), unhooked in tearDown.
	 *
	 * @var WC_Stripe_Blocks_Support[]
	 */
	private $initialized_blocks_support = [];

	/**
	 * Whether a test replaced the current screen.
	 *
	 * @var bool
	 */
	private $replaced_current_screen = false;

	/**
	 * The current screen before a test switched into an admin context.
	 *
	 * @var WP_Screen|null
	 */
	private $original_current_screen = null;

	/**
	 * Whether a test replaced the global post.
	 *
	 * @var bool
	 */
	private $replaced_global_post = false;

	/**
	 * The global post before a test replaced it.
	 *
	 * @var WP_Post|null
	 */
	private $original_global_post = null;

	/**
	 * Replaces the gateway returned by WC_Stripe::get_main_stripe_gateway() with the given instance.
	 *
	 * The property is protected and memoized, so we inject through reflection and restore it in
	 * tearDown to keep the singleton clean for sibling tests.
	 *
	 * @param object $gateway The gateway (or mock) to inject.
	 *
	 * @return void
	 */
	private function set_main_stripe_gateway( $gateway ): void {
		$property = new ReflectionProperty( WC_Stripe::class, 'stripe_gateway' );
		$property->setAccessible( true );

		if ( ! property_exists( $this, 'original_main_gateway' ) || null === $this->original_main_gateway ) {
			$this->original_main_gateway = $property->getValue( WC_Stripe::get_instance() );
		}

		$property->setValue( WC_Stripe::get_instance(), $gateway );
	}

	/**
	 * Restores the original main gateway and removes the empty-gateways filter.
	 *
	 * @return void
	 */
	public function tearDown(): void {
		$property = new ReflectionProperty( WC_Stripe::class, 'stripe_gateway' );
		$property->setAccessible( true );
		$property->setValue( WC_Stripe::get_instance(), $this->original_main_gateway );
		$this->original_main_gateway = null;

		remove_filter( 'woocommerce_available_payment_gateways', '__return_empty_array', 100 );

		if ( $this->replaced_current_screen ) {
			$GLOBALS['current_screen']     = $this->original_current_screen;
			$this->original_current_screen = null;
			$this->replaced_current_screen = false;
		}

		if ( $this->replaced_global_post ) {
			$GLOBALS['post']            = $this->original_global_post;
			$this->original_global_post = null;
			$this->replaced_global_post = false;
		}

		// WP_Scripts and WP_Styles are globals shared across the suite.
		// Ensure that we clean up after each test.
		wp_dequeue_style( $this->get_block_style_handle() );
		wp_deregister_style( $this->get_block_style_handle() );

		$script_handles = [
			$this->get_block_script_handle(),
			'stripe',
			'wc-stripe-checkout-settings',
			WC_Stripe_Test_Helper::get_class_const_value( WC_Stripe_Express_Checkout_Element::class, 'EXPRESS_CHECKOUT_SCRIPT_HANDLE', 'string' ),
		];
		foreach ( array_merge( $script_handles, $this->registered_test_scripts ) as $handle ) {
			wp_dequeue_script( $handle );
			wp_deregister_script( $handle );
		}
		$this->registered_test_scripts = [];

		// The constructor registers this at a priority unique to it, and it throws when it
		// fires, so a leaked instance would abort an unrelated test's checkout.
		remove_all_actions( 'woocommerce_rest_checkout_process_payment_with_context', 10000 );
		remove_all_actions( 'woocommerce_rest_checkout_process_payment_with_context', 10002 );
		remove_all_actions( 'woocommerce_rest_checkout_process_payment_with_context', 1 );

		$checkout_state = new ReflectionProperty( WC_Stripe::class, 'checkout_state' );
		$checkout_state->setAccessible( true );
		$checkout_state->setValue( WC_Stripe::get_instance(), null );

		foreach ( $this->initialized_blocks_support as $blocks_support ) {
			remove_filter( 'woocommerce_hydration_request_after_callbacks', [ $blocks_support, 'clear_hydrated_payment_method_for_default_token' ] );
			remove_filter( 'render_block_woocommerce/checkout', [ $blocks_support, 'maybe_enqueue_blocks_style' ] );
			remove_filter( 'render_block_woocommerce/checkout', [ $blocks_support, 'render_checkout_session_recovery_notice' ] );
			remove_filter( 'render_block_woocommerce/cart', [ $blocks_support, 'maybe_enqueue_blocks_style' ] );
			remove_filter( 'register_block_type_args', [ $blocks_support, 'maybe_add_blocks_style_to_woocommerce_blocks_editor_styles' ] );
			remove_action( 'enqueue_block_assets', [ $blocks_support, 'maybe_register_blocks_style_for_editor' ], 20 );
			remove_action( 'enqueue_block_editor_assets', [ $blocks_support, 'maybe_enqueue_blocks_style_for_editor' ], 20 );
		}
		$this->initialized_blocks_support = [];

		parent::tearDown();
	}

	/**
	 * Registers a stub script and records it for teardown.
	 *
	 * @param string   $handle Script handle.
	 * @param string[] $deps   Script dependencies.
	 *
	 * @return void
	 */
	private function register_test_script( string $handle, array $deps = [] ): void {
		$this->registered_test_scripts[] = $handle;
		wp_register_script( $handle, 'https://example.org/' . $handle . '.js', $deps, '1.0.0', true );
	}

	/**
	 * Returns a blocks-support instance with its hooks registered, tracked for teardown.
	 *
	 * @return WC_Stripe_Blocks_Support
	 */
	private function get_initialized_blocks_support(): WC_Stripe_Blocks_Support {
		$blocks_support = new WC_Stripe_Blocks_Support();
		$blocks_support->initialize();

		$this->initialized_blocks_support[] = $blocks_support;

		return $blocks_support;
	}

	/**
	 * Builds an Express Checkout helper whose page/visibility guards return fixed values.
	 *
	 * @param bool $page_supported                      Return value for is_page_supported().
	 * @param bool $should_show_express_checkout_button Return value for should_show_express_checkout_button().
	 *
	 * @return WC_Stripe_Express_Checkout_Helper
	 */
	private function create_express_checkout_helper( bool $page_supported, bool $should_show_express_checkout_button ): WC_Stripe_Express_Checkout_Helper {
		$helper = $this->getMockBuilder( WC_Stripe_Express_Checkout_Helper::class )
			->disableOriginalConstructor()
			->onlyMethods( [ 'is_page_supported', 'should_show_express_checkout_button' ] )
			->getMock();

		$helper->method( 'is_page_supported' )
			->willReturn( $page_supported );
		$helper->method( 'should_show_express_checkout_button' )
			->willReturn( $should_show_express_checkout_button );

		return $helper;
	}

	/**
	 * Builds an Express Checkout element around the given helper. scripts() and javascript_params()
	 * are stubbed so tests can observe the enqueue without building the full ECE config.
	 *
	 * @param WC_Stripe_Express_Checkout_Helper $helper The helper to attach.
	 *
	 * @return WC_Stripe_Express_Checkout_Element&\PHPUnit\Framework\MockObject\MockObject
	 */
	private function create_express_checkout_element( WC_Stripe_Express_Checkout_Helper $helper ) {
		$element = $this->getMockBuilder( WC_Stripe_Express_Checkout_Element::class )
			->disableOriginalConstructor()
			->onlyMethods( [ 'scripts', 'javascript_params' ] )
			->getMock();
		$element->method( 'javascript_params' )->willReturn( [] );
		$element->express_checkout_helper = $helper;

		return $element;
	}

	/**
	 * Sets up the conditions maybe_enqueue_blocks_style_for_editor() checks for.
	 *
	 * @param WC_Stripe_Blocks_Support $blocks_support The instance under test.
	 * @param string                   $screen         One of 'front-end', 'classic-editor', 'block-editor' or 'site-editor'.
	 * @param bool                     $is_enabled     Whether Stripe is enabled.
	 * @param bool                     $has_checkout   Whether the current post contains the Checkout block.
	 *
	 * @return void
	 */
	private function set_up_editor_context( WC_Stripe_Blocks_Support $blocks_support, string $screen, bool $is_enabled, bool $has_checkout ): void {
		$this->replaced_current_screen = true;
		$this->original_current_screen = $GLOBALS['current_screen'] ?? null;

		switch ( $screen ) {
			case 'front-end':
				// is_admin() falls back to WP_ADMIN, which is undefined under PHPUnit, when there's no screen.
				$current_screen = null;
				break;
			case 'classic-editor':
				$current_screen = WP_Screen::get( 'page' );
				$current_screen->is_block_editor( false );
				break;
			case 'block-editor':
				$current_screen = WP_Screen::get( 'page' );
				$current_screen->is_block_editor( true );
				break;
			case 'site-editor':
				$current_screen = WP_Screen::get( 'site-editor' );
				$current_screen->is_block_editor( true );
				break;
			default:
				$this->fail( "Unknown editor screen: {$screen}" );
		}
		$GLOBALS['current_screen'] = $current_screen;

		$settings = new ReflectionProperty( WC_Stripe_Blocks_Support::class, 'settings' );
		$settings->setAccessible( true );
		$settings->setValue( $blocks_support, [ 'enabled' => $is_enabled ? 'yes' : 'no' ] );

		// OC short-circuits is_active() to true, so the per-method availability checks don't need stubbing.
		$gateway = $this->getMockBuilder( WC_Stripe_UPE_Payment_Gateway::class )
			->setConstructorArgs( [] )
			->onlyMethods( [ 'should_render_optimized_checkout' ] )
			->getMock();
		$gateway->method( 'should_render_optimized_checkout' )->willReturn( true );
		$this->set_main_stripe_gateway( $gateway );

		$this->replaced_global_post = true;
		$this->original_global_post = $GLOBALS['post'] ?? null;
		$GLOBALS['post']            = self::factory()->post->create_and_get(
			[
				'post_type'    => 'page',
				'post_content' => $has_checkout ? '<!-- wp:woocommerce/checkout /-->' : '<!-- wp:paragraph --><p>Hello</p><!-- /wp:paragraph -->',
			]
		);
	}

	/**
	 * Invokes the private get_gateway_javascript_params() on a fresh blocks-support instance.
	 *
	 * @return array
	 */
	private function invoke_get_gateway_javascript_params(): array {
		$blocks_support = new WC_Stripe_Blocks_Support();
		$method         = new ReflectionMethod( WC_Stripe_Blocks_Support::class, 'get_gateway_javascript_params' );
		$method->setAccessible( true );

		return $method->invoke( $blocks_support );
	}

	/**
	 * In the Cart/Checkout block editor with OC enabled and card disabled, the consolidated 'stripe'
	 * gateway is unavailable and the per-method gateways are filtered out, so neither availability
	 * branch fires. The OC fallback must still build the config so the OC element registers as 'stripe'.
	 *
	 * @return void
	 */
	public function test_get_gateway_javascript_params_falls_back_to_oc_config_when_no_gateway_available(): void {
		$expected_config = [
			'shouldShowOptimizedCheckout' => true,
			'paymentMethodsConfig'        => [ WC_Stripe_Payment_Methods::OC => [ 'title' => 'Stripe' ] ],
		];

		$gateway = $this->getMockBuilder( WC_Stripe_UPE_Payment_Gateway::class )
			->setConstructorArgs( [] )
			->onlyMethods( [ 'should_render_optimized_checkout', 'javascript_params' ] )
			->getMock();
		$gateway->method( 'should_render_optimized_checkout' )->willReturn( true );
		$gateway->method( 'javascript_params' )->willReturn( $expected_config );

		$this->set_main_stripe_gateway( $gateway );
		// Force get_available_payment_gateways() empty so both availability branches miss.
		add_filter( 'woocommerce_available_payment_gateways', '__return_empty_array', 100 );

		$this->assertSame( $expected_config, $this->invoke_get_gateway_javascript_params() );
	}

	/**
	 * Without the OC editor context, an unavailable gateway must yield an empty config so the
	 * fallback does not leak the gateway params onto pages where Stripe genuinely is not available.
	 *
	 * @return void
	 */
	public function test_get_gateway_javascript_params_returns_empty_when_not_optimized_checkout(): void {
		$gateway = $this->getMockBuilder( WC_Stripe_UPE_Payment_Gateway::class )
			->setConstructorArgs( [] )
			->onlyMethods( [ 'should_render_optimized_checkout', 'javascript_params' ] )
			->getMock();
		$gateway->method( 'should_render_optimized_checkout' )->willReturn( false );
		$gateway->expects( $this->never() )->method( 'javascript_params' );

		$this->set_main_stripe_gateway( $gateway );
		add_filter( 'woocommerce_available_payment_gateways', '__return_empty_array', 100 );

		$this->assertSame( [], $this->invoke_get_gateway_javascript_params() );
	}

	public function test_get_gateway_javascript_params_preserves_empty_gateway_configuration(): void {
		$gateway = $this->getMockBuilder( WC_Stripe_UPE_Payment_Gateway::class )
			->setConstructorArgs( [] )
			->onlyMethods( [ 'javascript_params' ] )
			->getMock();
		$gateway->expects( $this->once() )->method( 'javascript_params' )->willReturn( [] );
		$this->set_main_stripe_gateway( $gateway );
		$available_gateways = static function () use ( $gateway ) {
			return [ 'stripe' => $gateway ];
		};
		add_filter( 'woocommerce_available_payment_gateways', $available_gateways, 100 );

		try {
			$this->assertSame( [], $this->invoke_get_gateway_javascript_params() );
		} finally {
			remove_filter( 'woocommerce_available_payment_gateways', $available_gateways, 100 );
		}
	}

	/**
	 * WooCommerce resolves payment method script dependencies on every request, so enqueuing the
	 * stylesheet from the script registration callback loaded it store-wide. It must only register.
	 *
	 * @return void
	 */
	public function test_get_payment_method_script_handles_registers_style_without_enqueuing_it(): void {
		$blocks_support = new WC_Stripe_Blocks_Support();

		$handles = $blocks_support->get_payment_method_script_handles();

		$this->assertSame( [ $this->get_block_script_handle() ], $handles );
		$this->assertContains( 'wc-stripe-checkout-settings', wp_scripts()->registered[ $this->get_block_script_handle() ]->deps );
		$this->assertContains( 'jquery-blockui', wp_scripts()->registered[ $this->get_block_script_handle() ]->deps );
		$this->assertNotContains( 'wc-stripe-upe-classic', wp_scripts()->registered[ $this->get_block_script_handle() ]->deps );
		$this->assertTrue( wp_style_is( $this->get_block_style_handle(), 'registered' ) );
		$this->assertFalse( wp_style_is( $this->get_block_style_handle(), 'enqueued' ) );
	}

	/**
	 * Ensure RTL support is registered.
	 *
	 * @return void
	 */
	public function test_registered_style_is_flagged_for_rtl_replacement(): void {
		( new WC_Stripe_Blocks_Support() )->get_payment_method_script_handles();

		$this->assertSame( 'replace', wp_styles()->get_data( $this->get_block_style_handle(), 'rtl' ) );
	}

	/**
	 * The enqueue hangs off a render_block filter, so it must pass the rendered markup straight back.
	 *
	 * @return void
	 */
	public function test_maybe_enqueue_blocks_style_returns_content_unchanged(): void {
		$blocks_support = new WC_Stripe_Blocks_Support();
		$content        = '<div class="wp-block-woocommerce-checkout"></div>';

		$this->assertSame( $content, $blocks_support->maybe_enqueue_blocks_style( $content ) );
	}

	/**
	 * Our script handle is never enqueued directly - WooCommerce adds it as a dependency of
	 * the Cart and Checkout block scripts. These cases test various dependency shapes
	 * to make sure our logic handles all cases correctly.
	 *
	 * @dataProvider provider_blocks_script_dependency_shapes
	 *
	 * @param array  $scripts_to_register Handle => dependencies map of stub scripts to register.
	 * @param string $handle_to_enqueue   The handle the page enqueues.
	 * @param bool   $expected_enqueued   Whether the block stylesheet should end up enqueued.
	 *
	 * @return void
	 */
	public function test_maybe_enqueue_blocks_style_follows_script_dependency_graph( array $scripts_to_register, string $handle_to_enqueue, bool $expected_enqueued ): void {
		$blocks_support = new WC_Stripe_Blocks_Support();
		$blocks_support->get_payment_method_script_handles();

		foreach ( $scripts_to_register as $handle => $deps ) {
			$this->register_test_script( $handle, $deps );
		}
		wp_enqueue_script( $handle_to_enqueue );

		$blocks_support->maybe_enqueue_blocks_style( '' );

		$this->assertSame( $expected_enqueued, wp_style_is( $this->get_block_style_handle(), 'enqueued' ) );
	}

	/**
	 * @return array[]
	 */
	public function provider_blocks_script_dependency_shapes(): array {
		return [
			'directly enqueued'                => [
				[],
				$this->get_block_script_handle(),
				true,
			],
			'dependency of the checkout block' => [
				[ 'wc-checkout-block-frontend' => [ $this->get_block_script_handle() ] ],
				'wc-checkout-block-frontend',
				true,
			],
			'dependency of the cart block'     => [
				[ 'wc-cart-block-frontend' => [ $this->get_block_script_handle() ] ],
				'wc-cart-block-frontend',
				true,
			],
			'transitive dependency'            => [
				[
					'wc-checkout-block-frontend' => [ $this->get_block_script_handle() ],
					'theme-checkout-extras'      => [ 'wc-checkout-block-frontend' ],
				],
				'theme-checkout-extras',
				true,
			],
			'unrelated script only'            => [
				[ 'theme-scripts' => [] ],
				'theme-scripts',
				false,
			],
		];
	}

	public function test_maybe_enqueue_blocks_style_does_nothing_without_an_enqueued_script(): void {
		$blocks_support = new WC_Stripe_Blocks_Support();
		$blocks_support->get_payment_method_script_handles();

		$blocks_support->maybe_enqueue_blocks_style( '' );

		$this->assertFalse( wp_style_is( $this->get_block_style_handle(), 'enqueued' ) );
	}

	/**
	 * Ensure that we correctly add our blocks stylesheet to the Cart and Checkout blocks in the editor.
	 *
	 * @dataProvider provider_block_type_editor_style_args
	 *
	 * @param string   $block_name      Block type name.
	 * @param array    $args            Registration arguments.
	 * @param string[] $expected_handles Expected editor style handles on the resulting block type.
	 * @param string   $screen           Screen context, as accepted by set_up_editor_context().
	 * @param bool     $is_enabled       Whether Stripe is enabled.
	 *
	 * @return void
	 */
	public function test_block_type_editor_styles_include_blocks_style( string $block_name, array $args, array $expected_handles, string $screen = 'block-editor', bool $is_enabled = true ): void {
		$blocks_support = $this->get_initialized_blocks_support();
		$this->set_up_editor_context( $blocks_support, $screen, $is_enabled, false );

		// Constructing a block type runs the `register_block_type_args` filter without touching the global registry.
		$block_type = new WP_Block_Type( $block_name, $args );

		$this->assertSame( $expected_handles, $block_type->editor_style_handles );
	}

	/**
	 * Data provider for {@see test_block_type_editor_styles_include_blocks_style()}.
	 *
	 * @return array[]
	 */
	public function provider_block_type_editor_style_args(): array {
		$handle = $this->get_block_style_handle();

		return [
			'checkout, editor_style string'     => [ 'woocommerce/checkout', [ 'editor_style' => 'wc-blocks-editor-style' ], [ 'wc-blocks-editor-style', $handle ] ],
			'cart, editor_style string'         => [ 'woocommerce/cart', [ 'editor_style' => 'wc-blocks-editor-style' ], [ 'wc-blocks-editor-style', $handle ] ],
			'checkout, editor_style array'      => [ 'woocommerce/checkout', [ 'editor_style' => [ 'a', 'b' ] ], [ 'a', 'b', $handle ] ],
			'checkout, editor_style_handles'    => [ 'woocommerce/checkout', [ 'editor_style_handles' => [ 'a' ] ], [ 'a', $handle ] ],
			'checkout, both keys'               => [
				'woocommerce/checkout',
				[
					'editor_style_handles' => [ 'from-metadata' ],
					'editor_style'         => 'from-settings',
				],
				[ 'from-settings', $handle ],
			],
			'checkout, no editor styles'        => [ 'woocommerce/checkout', [], [ $handle ] ],
			'checkout, handle already present'  => [ 'woocommerce/checkout', [ 'editor_style' => [ $handle ] ], [ $handle ] ],
			'unrelated block is left untouched' => [ 'woocommerce/mini-cart', [ 'editor_style' => 'wc-blocks-editor-style' ], [ 'wc-blocks-editor-style' ] ],
			'front end is left untouched'       => [ 'woocommerce/checkout', [ 'editor_style' => 'wc-blocks-editor-style' ], [ 'wc-blocks-editor-style' ], 'front-end' ],
			'stripe disabled is left untouched' => [ 'woocommerce/checkout', [ 'editor_style' => 'wc-blocks-editor-style' ], [ 'wc-blocks-editor-style' ], 'block-editor', false ],
		];
	}

	/**
	 * Unexpected values from other filter callbacks must be passed through untouched.
	 *
	 * @return void
	 */
	public function test_maybe_add_blocks_style_to_woocommerce_blocks_editor_styles_passes_through_non_array_args(): void {
		$blocks_support = new WC_Stripe_Blocks_Support();

		$this->assertSame( 'not-an-array', $blocks_support->maybe_add_blocks_style_to_woocommerce_blocks_editor_styles( 'not-an-array', 'woocommerce/checkout' ) );
	}

	/**
	 * On the front end the Express Checkout scripts are already loaded via WC_Stripe_Express_Checkout_Element. The
	 * blocks logic must not rebuild and re-localize their params.
	 *
	 * @dataProvider provider_express_checkout_guards
	 *
	 * @param bool $page_supported  Return value for is_page_supported().
	 * @param bool $should_show_ece Return value for should_show_express_checkout_button().
	 *
	 * @return void
	 */
	public function test_maybe_enqueue_blocks_style_does_not_load_express_checkout_scripts_on_front_end( bool $page_supported, bool $should_show_ece ): void {
		$element = $this->create_express_checkout_element(
			$this->create_express_checkout_helper( $page_supported, $should_show_ece )
		);
		$element->expects( $this->never() )
			->method( 'scripts' );

		$blocks_support = new WC_Stripe_Blocks_Support( null, $element );
		$blocks_support->get_payment_method_script_handles();
		wp_enqueue_script( $this->get_block_script_handle() );

		$blocks_support->maybe_enqueue_blocks_style( '' );
		$blocks_support->maybe_enqueue_blocks_style( '' );

		$this->assertTrue( wp_style_is( $this->get_block_style_handle(), 'enqueued' ) );
	}

	/**
	 * The blocks config must use the same notion of "active" as the script dependency, so the
	 * frontend never tries to render ECE on a page where its script was not loaded.
	 *
	 * @dataProvider provider_express_checkout_guards
	 *
	 * @param bool $page_supported  Return value for is_page_supported().
	 * @param bool $should_show_ece Return value for should_show_express_checkout_button().
	 * @param bool $expected        Expected shouldShowExpressCheckoutButton value.
	 *
	 * @return void
	 */
	public function test_get_payment_method_data_reports_express_checkout_active_state( bool $page_supported, bool $should_show_ece, bool $expected ): void {
		$element        = $this->create_express_checkout_element(
			$this->create_express_checkout_helper( $page_supported, $should_show_ece )
		);
		$blocks_support = new WC_Stripe_Blocks_Support( null, $element );

		$data = $blocks_support->get_payment_method_data();

		$this->assertSame( $expected, $data['shouldShowExpressCheckoutButton'] );
	}

	/**
	 * Data provider for multiple tests.
	 *
	 * @return array[]
	 */
	public function provider_express_checkout_guards(): array {
		return [
			'page supported and button shown' => [ true, true, true ],
			'page not supported'              => [ false, true, false ],
			'button hidden'                   => [ true, false, false ],
			'neither'                         => [ false, false, false ],
		];
	}

	/**
	 * The active state is read from several hooks per request, so the helper checks must run once.
	 *
	 * @return void
	 */
	public function test_express_checkout_active_state_is_memoized(): void {
		$helper = $this->getMockBuilder( WC_Stripe_Express_Checkout_Helper::class )
			->disableOriginalConstructor()
			->onlyMethods( [ 'is_page_supported', 'should_show_express_checkout_button' ] )
			->getMock();
		$helper->expects( $this->once() )->method( 'is_page_supported' )->willReturn( true );
		$helper->expects( $this->once() )->method( 'should_show_express_checkout_button' )->willReturn( true );

		$blocks_support = new WC_Stripe_Blocks_Support( null, $this->create_express_checkout_element( $helper ) );

		$blocks_support->get_payment_method_script_handles();
		$data = $blocks_support->get_payment_method_data();

		$this->assertTrue( $data['shouldShowExpressCheckoutButton'] );
	}

	/**
	 * @dataProvider provider_render_time_hooks
	 *
	 * @param string $hook              Hook name.
	 * @param string $method            Callback method on the blocks-support instance.
	 * @param int    $expected_priority Expected registration priority.
	 *
	 * @return void
	 */
	public function test_initialize_registers_render_time_hooks( string $hook, string $method, int $expected_priority ): void {
		$blocks_support = $this->get_initialized_blocks_support();

		$this->assertSame( $expected_priority, has_filter( $hook, [ $blocks_support, $method ] ) );
	}

	/**
	 * @return array[]
	 */
	public function provider_render_time_hooks(): array {
		return [
			'checkout block render'   => [ 'render_block_woocommerce/checkout', 'maybe_enqueue_blocks_style', 10 ],
			'checkout recovery'       => [ 'render_block_woocommerce/checkout', 'render_checkout_session_recovery_notice', 10 ],
			'cart block render'       => [ 'render_block_woocommerce/cart', 'maybe_enqueue_blocks_style', 10 ],
			'block type registration' => [ 'register_block_type_args', 'maybe_add_blocks_style_to_woocommerce_blocks_editor_styles', 10 ],
		];
	}

	/**
	 * The hydration workaround must not be hooked where WooCommerce reads an empty payment method as "select nothing".
	 */
	public function test_initialize_registers_hydration_workaround_only_when_wc_needs_it(): void {
		$blocks_support = $this->get_initialized_blocks_support();
		$expected       = WC_Stripe_Helper::is_wc_lt( '11.3.0' ) ? 10 : false;

		$this->assertSame( $expected, has_filter( 'woocommerce_hydration_request_after_callbacks', [ $blocks_support, 'clear_hydrated_payment_method_for_default_token' ] ) );
	}

	/**
	 * Blocks must choose the token marked as default when several Stripe tokens exist.
	 */
	public function test_checkout_hydration_defers_default_stripe_token_selection_to_blocks(): void {
		$user_id = $this->factory->user->create();
		wp_set_current_user( $user_id );
		$this->create_saved_card( $user_id, 'pm_first' );
		$this->create_saved_card( $user_id, 'pm_default', WC_Stripe_UPE_Payment_Gateway::ID, true );

		$response = new WP_REST_Response(
			[
				'payment_method' => WC_Stripe_UPE_Payment_Gateway::ID,
				'customer_id'    => $user_id,
			]
		);
		$request  = new WP_REST_Request( 'GET', '/wc/store/v1/checkout' );

		$result = $this->filter_checkout_hydration( $response, $request );

		$this->assertSame( $response, $result );
		$this->assertSame(
			[
				'payment_method' => '',
				'customer_id'    => $user_id,
			],
			$result->get_data()
		);
	}

	/**
	 * Hydration remains unchanged when Blocks already sees the default token first.
	 */
	public function test_checkout_hydration_keeps_gateway_when_default_token_is_first(): void {
		$user_id = $this->factory->user->create();
		wp_set_current_user( $user_id );
		$this->create_saved_card( $user_id, 'pm_default', WC_Stripe_UPE_Payment_Gateway::ID, true );
		$this->create_saved_card( $user_id, 'pm_second' );

		$response = new WP_REST_Response( [ 'payment_method' => WC_Stripe_UPE_Payment_Gateway::ID ] );
		$request  = new WP_REST_Request( 'GET', '/wc/store/v1/checkout' );

		$result = $this->filter_checkout_hydration( $response, $request );

		$this->assertSame( WC_Stripe_UPE_Payment_Gateway::ID, $result->get_data()['payment_method'] );
	}

	/**
	 * A token from another gateway does not prevent Blocks from finding the default.
	 */
	public function test_checkout_hydration_keeps_gateway_when_default_is_first_matching_token(): void {
		$user_id = $this->factory->user->create();
		wp_set_current_user( $user_id );
		$this->create_saved_card( $user_id, 'pm_card' );
		$this->create_saved_sepa_token( $user_id, 'pm_sepa_default', true );

		$sepa_gateway = WC_Stripe_Payment_Tokens::UPE_REUSABLE_GATEWAYS_BY_PAYMENT_METHOD[ WC_Stripe_Payment_Methods::SEPA_DEBIT ];
		$response     = new WP_REST_Response( [ 'payment_method' => $sepa_gateway ] );
		$request      = new WP_REST_Request( 'GET', '/wc/store/v1/checkout' );

		$result = $this->filter_checkout_hydration( $response, $request );

		$this->assertSame( $sepa_gateway, $result->get_data()['payment_method'] );
	}

	/**
	 * A default token hidden from Blocks must not affect the hydrated gateway.
	 */
	public function test_checkout_hydration_ignores_hidden_default_token(): void {
		$user_id = $this->factory->user->create();
		wp_set_current_user( $user_id );
		$this->create_saved_card( $user_id, 'pm_default', WC_Stripe_UPE_Payment_Gateway::ID, true );

		$response = new WP_REST_Response( [ 'payment_method' => WC_Stripe_UPE_Payment_Gateway::ID ] );
		$request  = new WP_REST_Request( 'GET', '/wc/store/v1/checkout' );

		add_filter( 'woocommerce_saved_payment_methods_list', '__return_empty_array', PHP_INT_MAX );
		try {
			$result = $this->filter_checkout_hydration( $response, $request );
		} finally {
			remove_filter( 'woocommerce_saved_payment_methods_list', '__return_empty_array', PHP_INT_MAX );
		}

		$this->assertSame( WC_Stripe_UPE_Payment_Gateway::ID, $result->get_data()['payment_method'] );
	}

	/**
	 * Checkout hydration must remain unchanged outside the matching Stripe case.
	 *
	 * @dataProvider provider_checkout_hydration_passthrough_cases
	 *
	 * @param string $route          Store API route.
	 * @param string $payment_method Hydrated payment method.
	 * @param bool   $logged_in      Whether a customer is logged in.
	 * @param bool   $has_token      Whether the customer has a default Stripe token.
	 */
	public function test_checkout_hydration_leaves_unrelated_responses_unchanged( string $route, string $payment_method, bool $logged_in, bool $has_token ): void {
		$user_id = $this->factory->user->create();
		wp_set_current_user( $user_id );
		if ( $has_token ) {
			$this->create_saved_card( $user_id, 'pm_default' );
		}
		wp_set_current_user( $logged_in ? $user_id : 0 );

		$response = new WP_REST_Response( [ 'payment_method' => $payment_method ] );
		$request  = new WP_REST_Request( 'GET', $route );

		$result = $this->filter_checkout_hydration( $response, $request );

		$this->assertSame( $payment_method, $result->get_data()['payment_method'] );
	}

	/**
	 * @return array[]
	 */
	public function provider_checkout_hydration_passthrough_cases(): array {
		return [
			'cart hydration'         => [ '/wc/store/v1/cart', WC_Stripe_UPE_Payment_Gateway::ID, true, true ],
			'another payment method' => [ '/wc/store/v1/checkout', 'cheque', true, true ],
			'another Stripe gateway' => [ '/wc/store/v1/checkout', WC_Stripe_UPE_Payment_Gateway::ID . '_' . WC_Stripe_Payment_Methods::SEPA_DEBIT, true, true ],
			'logged-out customer'    => [ '/wc/store/v1/checkout', WC_Stripe_UPE_Payment_Gateway::ID, false, true ],
			'no default token'       => [ '/wc/store/v1/checkout', WC_Stripe_UPE_Payment_Gateway::ID, true, false ],
		];
	}

	/**
	 * A default token owned by another gateway must not affect Stripe selection.
	 */
	public function test_checkout_hydration_leaves_non_stripe_default_token_unchanged(): void {
		$user_id = $this->factory->user->create();
		wp_set_current_user( $user_id );
		$this->create_saved_card( $user_id, 'other_default', 'cheque' );

		$response = new WP_REST_Response( [ 'payment_method' => WC_Stripe_UPE_Payment_Gateway::ID ] );
		$request  = new WP_REST_Request( 'GET', '/wc/store/v1/checkout' );

		$result = $this->filter_checkout_hydration( $response, $request );

		$this->assertSame( WC_Stripe_UPE_Payment_Gateway::ID, $result->get_data()['payment_method'] );
	}

	/**
	 * Hook values from other extensions must not cause type errors.
	 *
	 * @dataProvider provider_unexpected_checkout_hydration_values
	 *
	 * @param mixed $response Hydrated Store API response.
	 * @param mixed $request  Store API request.
	 */
	public function test_checkout_hydration_accepts_unexpected_hook_values( $response, $request ): void {
		$result = ( new WC_Stripe_Blocks_Support() )->clear_hydrated_payment_method_for_default_token( $response, [], $request );

		$this->assertSame( $response, $result );
	}

	/**
	 * @return array[]
	 */
	public function provider_unexpected_checkout_hydration_values(): array {
		return [
			'unexpected response' => [ new WP_Error( 'test_error' ), new WP_REST_Request( 'GET', '/wc/store/v1/checkout' ) ],
			'unexpected request'  => [ new WP_REST_Response( [ 'payment_method' => WC_Stripe_UPE_Payment_Gateway::ID ] ), null ],
		];
	}

	/**
	 * WooCommerce answers 200 with an empty payment status when it never handed the payment
	 * to the gateway, which would leave the order unpaid with nothing to show the shopper.
	 *
	 * @dataProvider provider_unprocessed_stripe_payment_methods
	 *
	 * @param string $payment_method The payment method id on the payment context.
	 *
	 * @return void
	 */
	public function test_fail_unprocessed_payment_throws_for_stripe_payment_methods( string $payment_method ): void {
		$blocks_support = new WC_Stripe_Blocks_Support();
		$order          = WC_Helper_Order::create_order();

		$context = new \Automattic\WooCommerce\StoreApi\Payments\PaymentContext();
		$context->set_payment_method( $payment_method );
		$context->set_order( $order );

		$result = new \Automattic\WooCommerce\StoreApi\Payments\PaymentResult();

		$this->expectException( Exception::class );
		$blocks_support->fail_unprocessed_payment( $context, $result );
	}

	/**
	 * The payment context arrives from a hook, so a context without an order must still
	 * produce the intended error rather than a fatal from the log line.
	 *
	 * @return void
	 */
	public function test_fail_unprocessed_payment_throws_when_the_context_has_no_order(): void {
		$blocks_support = $this->get_initialized_blocks_support();

		$context = new \Automattic\WooCommerce\StoreApi\Payments\PaymentContext();
		$context->set_payment_method( 'stripe' );

		$result = new \Automattic\WooCommerce\StoreApi\Payments\PaymentResult();

		$this->expectException( Exception::class );
		$blocks_support->fail_unprocessed_payment( $context, $result );
	}

	/**
	 * @return array[]
	 */
	public function provider_unprocessed_stripe_payment_methods(): array {
		return [
			'main gateway'      => [ 'stripe' ],
			'split UPE gateway' => [ 'stripe_us_bank_account' ],
		];
	}

	/**
	 * @dataProvider provider_processed_or_foreign_payments
	 *
	 * @param string $payment_method The payment method id on the payment context.
	 * @param string $status         The status already set on the payment result.
	 *
	 * @return void
	 */
	public function test_fail_unprocessed_payment_leaves_other_payments_alone( string $payment_method, string $status ): void {
		$blocks_support = new WC_Stripe_Blocks_Support();
		$order          = WC_Helper_Order::create_order();

		$context = new \Automattic\WooCommerce\StoreApi\Payments\PaymentContext();
		$context->set_payment_method( $payment_method );
		$context->set_order( $order );

		$result = new \Automattic\WooCommerce\StoreApi\Payments\PaymentResult( $status );

		$blocks_support->fail_unprocessed_payment( $context, $result );

		$this->assertSame( $status, $result->status );
	}

	/**
	 * @return array[]
	 */
	public function provider_processed_or_foreign_payments(): array {
		return [
			'payment succeeded'   => [ 'stripe', 'success' ],
			'payment failed'      => [ 'stripe', 'failure' ],
			'another gateway'     => [ 'cheque', '' ],
			'lookalike method id' => [ 'stripey', '' ],
			'unregistered split'  => [ 'stripe_not_a_payment_method', '' ],
		];
	}

	/**
	 * The recovery notice must survive Legacy's notice clearing and be consumed by the
	 * same Store Notices block that renders it after the browser reloads.
	 * Legacy defines WOOCOMMERCE_CHECKOUT, which cannot be reset between tests.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 * @dataProvider provide_checkout_notice_templates
	 * @param bool $has_store_notices Whether the template includes Store Notices before checkout.
	 */
	public function test_checkout_session_recovery_notice_survives_legacy_processing( bool $has_store_notices ): void {
		$original_session = WC()->session;
		WC()->session     = new WC_Session_Handler();
		$hook             = 'woocommerce_rest_checkout_process_payment_with_context';
		remove_all_actions( $hook );
		( new Legacy() )->init();
		$blocks_support = $this->get_initialized_blocks_support();

		$gateway = $this->createMock( WC_Payment_Gateway::class );
		$gateway->method( 'validate_fields' )->willReturn( true );
		$gateway->expects( $this->once() )->method( 'process_payment' )->willReturn(
			[
				'result'                             => 'failure',
				'errorMessage'                       => 'The payment amount no longer matches the order total.',
				'wc_stripe_checkout_session_refresh' => 'yes',
			]
		);
		$context = $this->createPartialMock( PaymentContext::class, [ 'get_payment_method_instance' ] );
		$context->method( 'get_payment_method_instance' )->willReturn( $gateway );
		$context->set_payment_method( 'stripe' );
		$context->set_order( WC_Helper_Order::create_order() );
		$result = new PaymentResult();

		try {
			do_action_ref_array( $hook, [ $context, &$result ] );

			$this->assertSame( 'failure', $result->status );
			$this->assertSame( 'yes', $result->payment_details['wc_stripe_checkout_session_refresh'] );
			$this->assertSame( 1, wc_notice_count( 'notice' ) );
			$this->assertSame( 0, wc_notice_count( 'error' ) );
			$message = wc_get_notices( 'notice' )[0]['notice'];
			$this->assertStringContainsString( 'enter your payment details again', $message );
			$this->assertNull( $blocks_support->render_checkout_session_recovery_notice( null ) );

			wc_add_notice( 'Unrelated error', 'error' );
			wc_add_notice( 'Unrelated notice', 'notice' );
			$content = '<div>Checkout</div>';
			$html    = $has_store_notices ? do_blocks( '<!-- wp:woocommerce/store-notices /-->' ) : '';
			$html   .= apply_filters( 'render_block_woocommerce/checkout', $content );
			$this->assertStringContainsString( $message, $html );
			$this->assertSame( 1, substr_count( $html, $message ) );
			$this->assertSame( $content, apply_filters( 'render_block_woocommerce/checkout', $content ) );
			$this->assertSame( $has_store_notices ? 0 : 2, wc_notice_count() );
			if ( ! $has_store_notices ) {
				$this->assertStringNotContainsString( 'Unrelated', $html );
				$this->assertSame( 'Unrelated error', wc_get_notices( 'error' )[0]['notice'] );
				$this->assertSame( 'Unrelated notice', array_values( wc_get_notices( 'notice' ) )[0]['notice'] );
			}
			$this->assertStringNotContainsString( $message, do_blocks( '<!-- wp:woocommerce/store-notices /-->' ) );
		} finally {
			wc_clear_notices();
			WC()->session = $original_session;
		}
	}

	/**
	 * @return array
	 */
	public function provide_checkout_notice_templates(): array {
		return [
			'with Store Notices'    => [ true ],
			'without Store Notices' => [ false ],
		];
	}

	/**
	 * Only an explicit Stripe recovery failure should leave a notice for the next page.
	 *
	 * @dataProvider provide_payments_without_checkout_recovery_notice
	 * @param string      $payment_method Payment method in the context.
	 * @param string      $status Payment result status.
	 * @param string|null $refresh Refresh flag, if present.
	 */
	public function test_other_payments_do_not_queue_checkout_recovery_notice( string $payment_method, string $status, ?string $refresh ): void {
		$original_session = WC()->session;
		WC()->session     = new WC_Session_Handler();
		$blocks_support   = new WC_Stripe_Blocks_Support();
		$context          = new PaymentContext();
		$context->set_payment_method( $payment_method );
		$result = new PaymentResult( $status );
		if ( null !== $refresh ) {
			$result->set_payment_details( [ 'wc_stripe_checkout_session_refresh' => $refresh ] );
		}

		try {
			$blocks_support->add_checkout_session_recovery_notice( $context, $result );
			$this->assertSame( 0, wc_notice_count() );
		} finally {
			WC()->session = $original_session;
		}
	}

	/**
	 * @return array
	 */
	public function provide_payments_without_checkout_recovery_notice(): array {
		return [
			'ordinary failure'       => [ 'stripe', 'failure', null ],
			'false refresh flag'     => [ 'stripe', 'failure', 'no' ],
			'successful payment'     => [ 'stripe', 'success', 'yes' ],
			'pending payment'        => [ 'stripe', 'pending', 'yes' ],
			'another gateway'        => [ 'cheque', 'failure', 'yes' ],
			'lookalike gateway name' => [ 'stripey', 'failure', 'yes' ],
		];
	}

	/**
	 * Ensure that the constructor registers the expected actions for the woocommerce_rest_checkout_process_payment_with_context hook.
	 *
	 * @return void
	 */
	public function test_constructor_registers_rest_checkout_process_payment_with_context_hooks(): void {
		$expected_actions = [
			'maybe_update_stripe_checkout_type'    => 1,
			'add_express_checkout_order_meta'      => 8,
			'add_stripe_intents'                   => 9999,
			'fail_unprocessed_payment'             => 10000,
			'add_checkout_session_recovery_notice' => 10002,
		];
		$blocks_support   = new WC_Stripe_Blocks_Support();

		foreach ( $expected_actions as $action => $priority ) {
			$this->assertSame( $priority, has_action( 'woocommerce_rest_checkout_process_payment_with_context', [ $blocks_support, $action ] ) );
		}
	}

	/**
	 * @dataProvider provide_checkout_type_payment_methods
	 *
	 * @param string $payment_method        The payment method id on the payment context.
	 * @param bool   $expected_is_store_api Whether the order should be flagged as a Store API checkout.
	 *
	 * @return void
	 */
	public function test_maybe_update_stripe_checkout_type( string $payment_method, bool $expected_is_store_api ): void {
		$blocks_support = new WC_Stripe_Blocks_Support();
		$order          = WC_Helper_Order::create_order();

		$context = new \Automattic\WooCommerce\StoreApi\Payments\PaymentContext();
		$context->set_payment_method( $payment_method );
		$context->set_order( $order );

		$blocks_support->maybe_update_stripe_checkout_type( $context );

		$this->assertSame( $expected_is_store_api, woocommerce_gateway_stripe()->get_checkout_state()->is_store_api_checkout( $order->get_id() ) );
	}

	/**
	 * Data provider for {@see test_maybe_update_stripe_checkout_type()}.
	 *
	 * @return array[]
	 */
	public function provide_checkout_type_payment_methods(): array {
		return [
			'main gateway'        => [ 'stripe', true ],
			'split UPE gateway'   => [ 'stripe_us_bank_account', true ],
			'another gateway'     => [ 'cheque', false ],
			'lookalike method id' => [ 'stripey', false ],
			'unregistered split'  => [ 'stripe_not_a_payment_method', false ],
		];
	}

	/**
	 * The payment context arrives from a hook, so a context without an order must be ignored rather than fatal.
	 *
	 * @return void
	 */
	public function test_maybe_update_stripe_checkout_type_ignores_context_without_order(): void {
		$blocks_support = new WC_Stripe_Blocks_Support();

		$context = new \Automattic\WooCommerce\StoreApi\Payments\PaymentContext();
		$context->set_payment_method( 'stripe' );

		$blocks_support->maybe_update_stripe_checkout_type( $context );

		$this->assertFalse( woocommerce_gateway_stripe()->get_checkout_state()->is_store_api_checkout( 0 ) );
	}

	private function create_saved_card( int $user_id, string $payment_method_id, string $gateway_id = WC_Stripe_UPE_Payment_Gateway::ID, bool $is_default = false ): WC_Stripe_Payment_Token_CC {
		$token = new WC_Stripe_Payment_Token_CC();
		$token->set_token( $payment_method_id );
		$token->set_gateway_id( $gateway_id );
		$token->set_card_type( 'visa' );
		$token->set_last4( '4242' );
		$token->set_expiry_month( '4' );
		$token->set_expiry_year( '2050' );
		$token->set_user_id( $user_id );
		$token->set_default( $is_default );
		$this->save_payment_token( $token );

		return $token;
	}

	private function create_saved_sepa_token( int $user_id, string $payment_method_id = 'pm_sepa_default', bool $is_default = false ): WC_Payment_Token_SEPA {
		$token = new WC_Payment_Token_SEPA();
		$token->set_token( $payment_method_id );
		$token->set_gateway_id( WC_Stripe_Payment_Tokens::UPE_REUSABLE_GATEWAYS_BY_PAYMENT_METHOD[ WC_Stripe_Payment_Methods::SEPA_DEBIT ] );
		$token->set_last4( '1234' );
		$token->set_user_id( $user_id );
		$token->set_default( $is_default );
		$this->save_payment_token( $token );

		return $token;
	}

	private function filter_checkout_hydration( WP_REST_Response $response, WP_REST_Request $request ): WP_REST_Response {
		$gateways        = WC()->payment_gateways->payment_gateways();
		$enabled_states  = [];
		$gateway_ids     = array_unique( WC_Stripe_Payment_Tokens::UPE_REUSABLE_GATEWAYS_BY_PAYMENT_METHOD );
		$payment_tokens  = WC_Stripe_Payment_Tokens::get_instance();
		$sync_callback   = [ $payment_tokens, 'woocommerce_get_customer_payment_tokens' ];
		$sync_was_hooked = $payment_tokens instanceof WC_Stripe_Payment_Tokens && false !== has_filter( 'woocommerce_get_customer_payment_tokens', $sync_callback );

		foreach ( $gateway_ids as $gateway_id ) {
			if ( isset( $gateways[ $gateway_id ] ) ) {
				$enabled_states[ $gateway_id ]    = $gateways[ $gateway_id ]->enabled;
				$gateways[ $gateway_id ]->enabled = 'yes';
			}
		}

		if ( $sync_was_hooked ) {
			// These fixtures exist only in WooCommerce, so remote reconciliation would remove them.
			remove_filter( 'woocommerce_get_customer_payment_tokens', $sync_callback, 10 );
		}

		try {
			return ( new WC_Stripe_Blocks_Support() )->clear_hydrated_payment_method_for_default_token( $response, [], $request );
		} finally {
			foreach ( $enabled_states as $gateway_id => $enabled ) {
				$gateways[ $gateway_id ]->enabled = $enabled;
			}
			if ( $sync_was_hooked ) {
				add_filter( 'woocommerce_get_customer_payment_tokens', $sync_callback, 10, 3 );
			}
		}
	}

	private function save_payment_token( WC_Payment_Token $token ): void {
		$payment_tokens = WC_Stripe_Payment_Tokens::get_instance();
		if ( ! $payment_tokens instanceof WC_Stripe_Payment_Tokens ) {
			$token->save();
			return;
		}

		$sync_callback = [ $payment_tokens, 'woocommerce_get_customer_payment_tokens' ];
		$save_callback = [ $payment_tokens, 'woocommerce_payment_token_set_default' ];
		$sync_hooked   = false !== has_filter( 'woocommerce_get_customer_payment_tokens', $sync_callback );
		$save_hooked   = false !== has_filter( 'woocommerce_payment_token_set_default', $save_callback );

		remove_filter( 'woocommerce_get_customer_payment_tokens', $sync_callback, 10 );
		remove_action( 'woocommerce_payment_token_set_default', $save_callback, 10 );

		try {
			$token->save();
		} finally {
			if ( $sync_hooked ) {
				add_filter( 'woocommerce_get_customer_payment_tokens', $sync_callback, 10, 3 );
			}
			if ( $save_hooked ) {
				add_action( 'woocommerce_payment_token_set_default', $save_callback, 10 );
			}
		}
	}

	private function get_block_script_handle(): string {
		return WC_Stripe_Test_Helper::get_class_const_value( WC_Stripe_Blocks_Support::class, 'BLOCKS_SCRIPT_HANDLE', 'string' );
	}

	private function get_block_style_handle(): string {
		return WC_Stripe_Test_Helper::get_class_const_value( WC_Stripe_Blocks_Support::class, 'BLOCKS_STYLE_HANDLE', 'string' );
	}
}
