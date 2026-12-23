const { defineConfig, globalIgnores } = require( 'eslint/config' );
const globals = require( 'globals' );
const woocommerce = require( '@woocommerce/eslint-plugin' );

module.exports = defineConfig( [
	globalIgnores( [
		'assets/',
		'build/',
		'docker/',
		'docs/',
		'includes/',
		'languages/',
		'phpunit-html/',
		'release/',
		'tasks/',
		'templates/',
		'tests/',
		'vendor/',
	] ),
	{
		files: [ '**/*.{js,jsx,ts,tsx}' ],
	},
	...woocommerce.configs.recommended,
	{
		languageOptions: {
			globals: {
				...globals.browser,
				...globals.node,
				_: false,
				Backbone: false,
				jQuery: false,
				wp: false,
			},
		},
		rules: {
			// Newer eslint-plugin-jsdoc no longer knows the global JSX namespace from @types/react.
			'jsdoc/no-undefined-types': [
				'error',
				{ definedTypes: [ 'JSX' ] },
			],
			'react-hooks/exhaustive-deps': 'error',
			'react-hooks/rules-of-hooks': 'error',
			'react/jsx-curly-brace-presence': [
				'error',
				{ props: 'never', children: 'never' },
			],
			'react/self-closing-comp': [
				'error',
				{ component: true, html: true },
			],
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
			'no-unused-vars': [
				'error',
				{
					varsIgnorePattern: 'React',
					// ESLint 9 started flagging unused catch bindings by default.
					caughtErrors: 'none',
				},
			],
			'@typescript-eslint/no-unused-vars': [
				'error',
				{
					varsIgnorePattern: 'React',
					caughtErrors: 'none',
				},
			],
			'@typescript-eslint/no-var-requires': 'off',
			'@typescript-eslint/no-require-imports': 'off',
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
			// Tests run on the Jest bundled with @wordpress/scripts, which
			// eslint-plugin-jest cannot find from the project root to detect the version.
			jest: { version: 30 },
			'import/resolver': { webpack: {} },
			// @wordpress/eslint-plugin set this until v18; import/order relies on it to
			// keep @wordpress packages grouped as internal, after third-party imports.
			'import/internal-regex':
				'^@wordpress/(?!(icons|interface|style-engine))',
			// List of modules that are externals in our webpack config.
			// This helps the `import/no-extraneous-dependencies` and
			//`import/no-unresolved` rules account for them.
			'import/core-modules': [
				'@woocommerce/blocks-checkout',
				'@woocommerce/blocks-registry',
				'@woocommerce/currency',
				'@woocommerce/settings',
				'@wordpress/commands',
				'@wordpress/data',
				'@wordpress/element',
				'@wordpress/i18n',
				'@wordpress/is-shallow-equal',
			],
		},
	},
	{
		// @woocommerce/eslint-plugin v4 turned these off (camelcase) and on
		// (no-use-before-define) for JavaScript, where they previously only
		// applied to TypeScript. Keep the JavaScript code held to its existing rules.
		files: [ '**/*.js', '**/*.jsx' ],
		rules: {
			camelcase: [ 'error', { properties: 'never' } ],
			'@typescript-eslint/no-use-before-define': 'off',
		},
	},
	{
		// The rebuilt settings UI is TypeScript-only.
		files: [ '**/*.ts', '**/*.tsx' ],
		rules: {
			// The base rule misreads parameter names in function types; the TypeScript rule handles these files.
			'no-unused-vars': 'off',
			'@typescript-eslint/ban-ts-comment': [
				'error',
				{ 'ts-expect-error': 'allow-with-description' },
			],
		},
	},
	{
		// CI helper scripts report their results on stdout.
		files: [ '.github/scripts/**' ],
		rules: {
			'no-console': 'off',
		},
	},
	{
		// Claude Code workflow scripts run in a sandbox that injects its API as globals.
		files: [ '.claude/workflows/**' ],
		languageOptions: {
			globals: {
				agent: 'readonly',
				args: 'readonly',
				log: 'readonly',
				parallel: 'readonly',
				phase: 'readonly',
				pipeline: 'readonly',
			},
		},
	},
	{
		files: [
			'**/@(test|__tests__)/**/*.[jt]s?(x)',
			'**/?(*.)test.[jt]s?(x)',
		],
		rules: {
			'testing-library/no-unnecessary-act': 'off',
			// Assumes user-event v14, whose events return promises; v13 (used here) is synchronous.
			'testing-library/await-async-events': 'off',
		},
	},
] );
