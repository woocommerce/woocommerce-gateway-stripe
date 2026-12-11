module.exports = {
	root: true,
	parser: '@babel/eslint-parser',
	extends: [
		'plugin:@woocommerce/eslint-plugin/recommended',
		'plugin:@typescript-eslint/recommended',
	],
	globals: {
		_: false,
		Backbone: false,
		jQuery: false,
		wp: false,
	},
	env: {
		browser: true,
		'jest/globals': true,
		node: true,
	},
	rules: {
		'react-hooks/exhaustive-deps': 'error',
		'react-hooks/rules-of-hooks': 'error',
		'react/jsx-curly-brace-presence': [
			'error',
			{ props: 'never', children: 'never' },
		],
		'react/self-closing-comp': [ 'error', { component: true, html: true } ],
		'@woocommerce/dependency-group': 'off',
		'import/no-useless-path-segments': [
			'error',
			{
				noUselessIndex: true,
			},
		],
		'import/order': [
			'error',
			{
				'newlines-between': 'never',
				pathGroups: [
					{
						pattern: 'wcstripe/**',
						group: 'internal',
					},
				],
			},
		],
		// The following are disabled temporarily, just to avoid issues with upcoming updates.
		// TODO: Re-enable these rules once more pressing issues are live.
		'no-unused-vars': [
			'error',
			{
				varsIgnorePattern: 'React',
			},
		],
		'@typescript-eslint/no-unused-vars': [
			'error',
			{
				varsIgnorePattern: 'React',
			},
		],
		'react/react-in-jsx-scope': 'off',
		'testing-library/no-unnecessary-act': 'off',
		'@typescript-eslint/no-empty-function': 'off',
		'@typescript-eslint/no-var-requires': 'off',
		'@wordpress/i18n-text-domain': [
			'error',
			{
				allowedTextDomain: 'woocommerce-gateway-stripe',
			},
		],
		// The package entry point bundles every icon (~94 KB), even if only one is used.
		'no-restricted-syntax': [
			'error',
			{
				selector: 'ImportDeclaration[source.value=/^gridicons$/]',
				message:
					"Do not import whole Gridicons, import them individually with 'gridicons/dist/icon-name'.",
			},
		],
	},
	settings: {
		react: {
			version: 'detect',
		},
		// Tests run on the Jest bundled with @wordpress/scripts, which this
		// plugin cannot find from the project root to detect the version.
		jest: { version: 30 },
		'import/resolver': { webpack: {} },
		jsdoc: { mode: 'typescript' },
		// List of modules that are externals in our webpack config.
		// This helps the `import/no-extraneous-dependencies` and
		//`import/no-unresolved` rules account for them.
		'import/core-modules': [
			'@woocommerce/blocks-checkout',
			'@woocommerce/blocks-registry',
			'@woocommerce/currency',
			'@woocommerce/settings',
			'@wordpress/i18n',
			'@wordpress/is-shallow-equal',
			'@wordpress/element',
			'@wordpress/data',
		],
	},
	overrides: [
		{
			// The rebuilt settings UI is TypeScript-only; its files need the TypeScript parser.
			files: [ '**/*.ts', '**/*.tsx' ],
			parser: '@typescript-eslint/parser',
			rules: {
				// The base rule misreads parameter names in function types; the TypeScript rule handles these files.
				'no-unused-vars': 'off',
				'@typescript-eslint/no-explicit-any': 'error',
				'@typescript-eslint/ban-ts-comment': [
					'error',
					{ 'ts-expect-error': 'allow-with-description' },
				],
				// TypeScript resolves imports itself; the webpack resolver doesn't read tsconfig paths for types.
				'import/no-unresolved': 'off',
				// Types replace JSDoc type annotations in TypeScript files.
				'jsdoc/require-param-type': 'off',
				'jsdoc/require-returns-type': 'off',
			},
		},
	],
	ignorePatterns: [
		'build/**',
		'node_modules/**',
		'phpunit-html/**',
		'release/**',
		'vendor/**',
	],
};
