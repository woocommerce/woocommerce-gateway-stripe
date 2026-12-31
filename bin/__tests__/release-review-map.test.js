const {
	parseLog,
	areaForPath,
	buildMap,
	resolveBase,
	main,
} = require( '../release-review/map' );

describe( 'release-review map', () => {
	it( 'parses commits and extracts the PR number', () => {
		const log = [
			'aaa\tFix thing (#123)',
			'bbb\tBump supported versions of WooCommerce',
		].join( '\n' );

		expect( parseLog( log ) ).toEqual( [
			{ sha: 'aaa', subject: 'Fix thing (#123)', pr: 123 },
			{
				sha: 'bbb',
				subject: 'Bump supported versions of WooCommerce',
				pr: null,
			},
		] );
	} );

	it.each( [
		[ 'client/classic/upe/deferred-intent.js', 'classic-checkout' ],
		[ 'client/classic/upe/__tests__/deferred-intent.test.js', 'ignored' ],
		[ 'client/blocks/upe/index.js', 'blocks-checkout' ],
		[ 'client/express-checkout/index.js', 'express-checkout' ],
		[
			'includes/class-wc-stripe-checkout-session-manager.php',
			'checkout-sessions',
		],
		[ 'includes/class-wc-stripe-webhook-handler.php', 'webhooks-orders' ],
		[
			'includes/compat/trait-wc-stripe-subscriptions.php',
			'subscriptions',
		],
		[ 'includes/migrations/class-migration.php', 'upgrade' ],
		[ 'woocommerce-gateway-stripe.php', 'upgrade' ],
		[ 'uninstall.php', 'upgrade' ],
		[ 'includes/admin/class-controller.php', 'settings-admin' ],
		[
			'includes/payment-methods/class-wc-stripe-upe-payment-method-klarna.php',
			'payment-methods',
		],
		[ 'includes/class-wc-stripe-helper.php', 'core' ],
		[ 'tests/phpunit/test-thing.php', 'ignored' ],
		[ 'tests/e2e/tests/checkout/adaptive-pricing.spec.js', 'ignored' ],
		[ 'changelog/fix-empty-cart-checkout-session', 'ignored' ],
		[ 'client/payment-method-icons/klarna/icon.svg', 'ignored' ],
		[ 'package.json', 'ignored' ],
	] )( 'maps %s to the %s area', ( file, area ) => {
		expect( areaForPath( file ) ).toBe( area );
	} );

	it( 'groups commits and files by area, largest area first', () => {
		const commits = [
			{ sha: 'aaa', subject: 'One (#1)', pr: 1 },
			{ sha: 'bbb', subject: 'Two (#2)', pr: 2 },
		];
		const filesBySha = {
			aaa: [
				'client/classic/upe/deferred-intent.js',
				'tests/js/thing.test.js',
			],
			bbb: [
				'client/classic/upe/index.js',
				'includes/class-wc-stripe-webhook-handler.php',
			],
		};

		const map = buildMap( commits, filesBySha );

		expect( map.areas.map( ( area ) => area.id ) ).toEqual( [
			'classic-checkout',
			'webhooks-orders',
		] );
		expect( map.areas[ 0 ].commits ).toEqual( commits );
		expect( map.areas[ 0 ].files ).toEqual( [
			'client/classic/upe/deferred-intent.js',
			'client/classic/upe/index.js',
		] );
		expect( map.areas[ 1 ].commits ).toEqual( [ commits[ 1 ] ] );
		expect( map.ignored_file_changes ).toBe( 1 );
		expect( map.ignored_files ).toEqual( [ 'tests/js/thing.test.js' ] );
	} );

	it( 'picks the newest earlier release tag that is an ancestor of the head', () => {
		// A patch release cut after the next minor is not an ancestor of it.
		const tags = [
			'11.1.0',
			'11.1.1',
			'11.1.2',
			'11.2.0',
			'not-a-version',
		];
		const isAncestor = ( tag ) => tag !== '11.1.2';

		expect( resolveBase( tags, '11.2.0', isAncestor ) ).toBe( '11.1.1' );
	} );

	it( 'returns null when no earlier release tag is an ancestor', () => {
		expect( resolveBase( [ '11.2.0' ], '11.2.0', () => true ) ).toBeNull();
	} );

	it.each( [ '11.3', 'release/11.3.0', '11.3.0-beta.1' ] )(
		'rejects %s as a version before touching git',
		( version ) => {
			expect( () =>
				main( [
					'--repo=/nonexistent',
					`--version=${ version }`,
					'--head=HEAD',
					'--out=/nonexistent/map-base.json',
				] )
			).toThrow( /--version must be a release number such as 11\.3\.0/ );
		}
	);
} );
