const path = require( 'path' );

module.exports = {
	testEnvironment: '<rootDir>/tests/js/jest-environment.js',
	testEnvironmentOptions: {
		browsers: [ 'chrome', 'firefox', 'safari' ],
	},
	preset: '@wordpress/jest-preset-default',
	rootDir: '../../',
	verbose: true,
	moduleDirectories: [ 'node_modules', '<rootDir>/client' ],
	restoreMocks: true,
	transform: {
		'^.+\\.m?[jt]sx?$': 'babel-jest',
	},
	transformIgnorePatterns: [
		'node_modules/(?!(?:@wordpress|@woocommerce|@emotion|memize)/)',
	],

	moduleNameMapper: {
		// Global mock for wordpress/data but individual tests can override if necessary
		'^@wordpress/data$': '<rootDir>/tests/js/__mocks__/wordpress-data.js',

		// Older direct dependencies keep a different `@wordpress/a11y` hoisted, so
		// without this a test's `jest.mock( '@wordpress/a11y' )` would miss the copy
		// that `@wordpress/components` calls (e.g. `<Notice />`'s speak()). The
		// components package's `exports` map blocks importing its nested copy by path.
		'^@wordpress/a11y$': require.resolve( '@wordpress/a11y', {
			paths: [
				path.dirname( require.resolve( '@wordpress/components' ) ),
			],
		} ),

		// Webpack loads `@wordpress/components` from WordPress core, so every bundled package shares one
		// copy at runtime. `@wordpress/admin-ui` installs a newer nested copy that fails to initialize
		// against this repo's other WordPress packages, so tests resolve it to the shared copy too.
		'^@wordpress/components$':
			'<rootDir>/node_modules/@wordpress/components',

		// @woocommerce/currency and @woocommerce/settings are webpack externals
		// (loaded from WooCommerce globals at runtime) and are not installed as
		// devDependencies.
		'^@woocommerce/currency$':
			'<rootDir>/tests/js/__mocks__/woocommerce-currency.js',
		'^@woocommerce/settings$':
			'<rootDir>/tests/js/__mocks__/woocommerce-settings.js',

		// Asset/file mocks
		'\\.(jpg|jpeg|png|gif|eot|otf|webp|svg|ttf|woff|woff2|mp4|webm|wav|mp3|m4a|aac|oga)$':
			'<rootDir>/tests/js/jest-file-mock.js',
		'^react$': '<rootDir>/node_modules/react',
		'^react-dom$': '<rootDir>/node_modules/react-dom',
		'^wcstripe(.*)$': '<rootDir>/client$1',
	},
	globalSetup: '<rootDir>/tests/js/jest-global-setup.js',
	globals: {
		wc_stripe_express_checkout_params: {},
	},
	setupFilesAfterEnv: [ '<rootDir>/tests/js/jest-setup.js' ],
	testPathIgnorePatterns: [
		'/node_modules/',
		'/vendor/',
		'<rootDir>/.*/build/',
		'<rootDir>/.*/build-module/',
		'<rootDir>/docker/',
		'<rootDir>/tests',
	],
	modulePathIgnorePatterns: [ '<rootDir>/docker/' ],
};
